<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankAttachmentRepository;
use App\Repository\BankTransactionRepository;
use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Twig\Environment;

/**
 * Export des operations d'une periode (CSV, Excel, PDF), utilisable comme justificatif:
 * chaque ligne porte sa nature, la personne concernee, le solde du compte apres l'operation et le nombre de pieces
 * jointes; le PDF rappelle les comptes, la periode et les totaux, et numerote ses pages.
 */
final class BankExportService
{
    private const HEADERS = ['Date', 'Compte', 'Libellé', 'Catégorie', 'Nature', 'Pour qui', 'Montant', 'Solde après', 'Statut', 'Vérification', 'Origine', 'Pièces jointes'];

    public function __construct(
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankAttachmentRepository $attachmentRepository,
        private readonly BankTransactionManager $transactionManager,
        private readonly BankAccountManager $accountManager,
        private readonly Environment $twig,
    ) {
    }

    public function csv(User $user, \DateTimeInterface $from, \DateTimeInterface $to, ?BankAccount $account = null): StreamedResponse
    {
        $rows = $this->rows($user, $from, $to, $account);
        $response = new StreamedResponse(function () use ($rows): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }
            fwrite($handle, "\xEF\xBB\xBF");
            TabularExport::csv($handle, self::HEADERS);
            foreach ($rows as $row) {
                TabularExport::csv($handle, $this->cells($row, ','));
            }
            fclose($handle);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $this->filename($from, $to, 'csv')));

        return $response;
    }

    public function xlsx(User $user, \DateTimeInterface $from, \DateTimeInterface $to, ?BankAccount $account = null): Response
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Opérations');
        $sheet->fromArray(self::HEADERS, null, 'A1');
        $line = 2;
        foreach ($this->rows($user, $from, $to, $account) as $row) {
            $cells = $this->cells($row, '.');
            // Montants et soldes en nombres, pour que le tableur puisse les additionner.
            $cells[6] = $row['amount'];
            $cells[7] = $row['balance'];
            $cells[11] = $row['attachments'] > 0 ? $row['attachments'] : null;
            TabularExport::xlsx($sheet, $line, $cells);
            ++$line;
        }
        $sheet->getStyle('A1:L1')->getFont()->setBold(true);
        $sheet->getStyle('G2:H' . max(2, $line - 1))->getNumberFormat()->setFormatCode('#,##0.00');
        foreach (range('A', 'L') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        $sheet->freezePane('A2');

        $response = new StreamedResponse(function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
        });
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $this->filename($from, $to, 'xlsx')));

        return $response;
    }

    public function pdf(User $user, \DateTimeInterface $from, \DateTimeInterface $to, ?BankAccount $account = null): string
    {
        $rows = $this->rows($user, $from, $to, $account);
        $income = 0.0;
        $expense = 0.0;
        $accounts = [];
        foreach ($rows as $row) {
            $accounts[$row['account']] = true;
            if ($row['transaction']->isTransfer()) {
                continue;
            }
            if ($row['amount'] >= 0) {
                $income += $row['amount'];
            } else {
                $expense -= $row['amount'];
            }
        }
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->twig->render('bank/export_pdf.html.twig', [
            'rows' => $rows,
            'from' => $from,
            'to' => $to,
            'accounts' => array_keys($accounts),
            'income' => round($income, 2),
            'expense' => round($expense, 2),
            'generatedAt' => new \DateTimeImmutable(),
        ]));
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();
        $canvas = $dompdf->getCanvas();
        $canvas->page_text($canvas->get_width() - 90, $canvas->get_height() - 28, 'Page {PAGE_NUM} / {PAGE_COUNT}', $dompdf->getFontMetrics()->getFont('DejaVu Sans'), 8, [0.28, 0.33, 0.41]);

        return $dompdf->output();
    }

    /**
     * Lignes de l'export, dans l'ordre chronologique. Le solde apres operation n'est donne que pour
     * les operations realisees: une operation prevue n'a pas encore touche le compte.
     *
     * @return list<array{transaction: BankTransaction, date: \DateTimeInterface, account: string, label: string, category: string, nature: string, member: string, amount: float, balance: ?float, status: string, verification: string, source: string, attachments: int}>
     */
    public function rows(User $user, \DateTimeInterface $from, \DateTimeInterface $to, ?BankAccount $account = null): array
    {
        $transactions = array_values(array_filter(
            $this->transactionRepository->findForPeriod($user, $from, $to),
            static fn (BankTransaction $transaction): bool => $account === null || $transaction->getAccount() === $account,
        ));
        usort($transactions, static fn (BankTransaction $left, BankTransaction $right): int => [$left->getDate()->format('Y-m-d'), $left->getId()] <=> [$right->getDate()->format('Y-m-d'), $right->getId()]);
        $attachments = $this->attachmentRepository->countsByTransaction($user);
        $dayBefore = \DateTimeImmutable::createFromInterface($from)->modify('-1 day');
        $balances = [];
        $rows = [];
        foreach ($transactions as $transaction) {
            $owner = $transaction->getAccount();
            if ($owner === null) {
                continue;
            }
            $balance = null;
            if ($transaction->isReal()) {
                $balances[$owner->getId()] ??= round($owner->getInitialBalance() + $this->transactionRepository->sumRealForAccountUntil($owner, $dayBefore), 2);
                $balance = $balances[$owner->getId()] = round($balances[$owner->getId()] + $transaction->getAmount(), 2);
            }
            $rows[] = [
                'transaction' => $transaction,
                'date' => $transaction->getDate(),
                'account' => $this->accountManager->displayName($owner),
                'label' => $this->transactionManager->label($transaction),
                'category' => $transaction->getCategory()?->getName() ?? '',
                'nature' => $transaction->isTransfer() ? 'Virement interne' : ($transaction->getAmount() < 0 ? 'Dépense' : (BankTransaction::NATURES[$transaction->getNature() ?? BankTransaction::NATURE_INCOME] ?? 'Revenu')),
                'member' => $transaction->getMember()?->getName() ?? 'Foyer',
                'amount' => $transaction->getAmount(),
                'balance' => $balance,
                'status' => $this->transactionManager->statusLabel($transaction),
                'verification' => $transaction->isReal() ? ($transaction->isVerified() ? 'Vérifiée le ' . $transaction->getVerifiedAt()?->format('d/m/Y') : 'Non vérifiée') : '',
                'source' => $this->transactionManager->sourceLabel($transaction),
                'attachments' => $attachments[(int) $transaction->getId()] ?? 0,
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<mixed>
     */
    private function cells(array $row, string $decimalSeparator): array
    {
        return [
            $row['date']->format('d/m/Y'),
            $row['account'],
            $row['label'],
            $row['category'],
            $row['nature'],
            $row['member'],
            number_format($row['amount'], 2, $decimalSeparator, ''),
            $row['balance'] !== null ? number_format($row['balance'], 2, $decimalSeparator, '') : '',
            $row['status'],
            $row['verification'],
            $row['source'],
            $row['attachments'] > 0 ? (string) $row['attachments'] : '',
        ];
    }

    private function filename(\DateTimeInterface $from, \DateTimeInterface $to, string $extension): string
    {
        return sprintf('bank-%s-%s.%s', $from->format('Ymd'), $to->format('Ymd'), $extension);
    }
}
