<?php

namespace App\Service;

use App\Entity\Care;
use App\Entity\MonthlyPayment;
use App\Entity\MonthlyPaymentAdjustment;
use App\Repository\MonthlyPaymentAdjustmentRepository;
use App\Repository\MonthlyPaymentInstallmentRepository;
use App\Twig\KidCareExtension;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Twig\Environment;

/**
 * Releve d'un mois solde: les gardes et leur montant, les reliquats recus, les versements, et ce qui est
 * reporte sur le mois suivant. Le CSV et le PDF portent exactement les memes lignes.
 */
final class PaymentExportService
{
    public function __construct(
        private readonly Environment $twig,
        private readonly ApplicationSettings $settings,
        private readonly KidCarePaymentLedger $ledger,
        private readonly MonthlyPaymentInstallmentRepository $installments,
        private readonly MonthlyPaymentAdjustmentRepository $adjustments,
    ) {}

    /**
     * @param Care[] $cares
     *
     * @return array{cares: list<array{care: Care, amount: string}>, installments: array<int, \App\Entity\MonthlyPaymentInstallment>, received: list<array{label: string, amount: float}>, carried: list<array{label: string, amount: float}>, carriedAmount: float}
     */
    public function statement(MonthlyPayment $payment, array $cares): array
    {
        $user = $payment->getUser();
        $rows = [];
        foreach ($cares as $care) {
            // Montant exact de la garde: jusqu'a quatre decimales, deux au minimum (3,325 pour 1,33 h a 2,50).
            $exact = number_format($user !== null ? $this->ledger->exactCareAmount($user, $care) : 0.0, 4, ',', '');
            $rows[] = ['care' => $care, 'amount' => preg_replace('/0{1,2}$/', '', $exact) ?? $exact];
        }
        $received = [];
        foreach ($this->adjustments->findForTarget($payment) as $adjustment) {
            $received[] = ['label' => KidCareExtension::adjustmentLabel($adjustment), 'amount' => $adjustment->getAmount()];
        }
        $carried = [];
        $carriedAmount = 0.0;
        if ($user !== null) {
            foreach ($this->adjustments->findForNanny($user, (string) $payment->getNannySnapshotKey()) as $adjustment) {
                if ($adjustment->isAutomatic() && $adjustment->getOriginMonth() === $payment->getMonth()) {
                    $carried[] = ['label' => KidCareExtension::adjustmentLabel($adjustment), 'amount' => $adjustment->getAmount()];
                    $carriedAmount += $adjustment->getAmount();
                }
            }
        }

        return ['cares' => $rows, 'installments' => $this->installments->findForPayment($payment), 'received' => $received, 'carried' => $carried, 'carriedAmount' => round($carriedAmount, 2)];
    }

    /** @param Care[] $cares */
    public function csv(MonthlyPayment $payment, array $cares): StreamedResponse
    {
        $filename = sprintf('paiement-%s-%s.csv', $payment->getMonth(), $payment->getPublicId());
        $statement = $this->statement($payment, $cares);
        $currency = $this->settings->currency();
        $money = static fn (float $amount): string => number_format($amount, 2, ',', '');
        $response = new StreamedResponse(function () use ($payment, $statement, $currency, $money): void {
            $handle = fopen('php://output', 'w');
            $line = static fn (array $cells) => fputcsv($handle, $cells, ';', '"', '');
            fwrite($handle, "\xEF\xBB\xBF");
            $line(['Mois', KidCareExtension::monthLabel($payment->getMonth())]);
            $line(['Nounou', $payment->getNannyDisplayName()]);
            $line(['Heures', number_format($payment->getTotalsHours(), 2, ',', '')]);
            $line(['Repas', $payment->getTotalMeals()]);
            $line(['Gardes du mois', $money($payment->getCareAmount()), $currency]);
            $line(['Reliquats reçus des mois précédents', $money($payment->getAdjustmentAmount()), $currency]);
            $line(['Dû pour ce mois', $money($payment->getTotalAmount()), $currency]);
            $line(['Versé', $money($payment->getPaidAmount()), $currency]);
            $line(['Reporté sur le mois suivant', $money($statement['carriedAmount']), $currency]);
            $line([]);
            $line(['Gardes']);
            $line(['Date', 'Début', 'Fin', 'Heures', 'Repas', 'Enfant', 'Montant']);
            foreach ($statement['cares'] as $row) {
                $care = $row['care'];
                $line([$care->getDate()->format('d/m/Y'), $care->getStartTime()->format('H:i'), $care->getEndTime()->format('H:i'), number_format($care->getHoursCount(), 2, ',', ''), $care->getMealsCount(), $care->getMember()?->getName() ?? '', $row['amount']]);
            }
            $line([]);
            $line(['Versements']);
            $line(['Date', 'Mode', 'Note', 'Montant']);
            foreach ($statement['installments'] as $installment) {
                $line([$installment->getPaidOn()->format('d/m/Y'), $installment->getModeLabel(), (string) $installment->getNote(), $money($installment->getAmount())]);
            }
            foreach (['Reliquats reçus' => $statement['received'], 'Reliquats reportés sur le mois suivant' => $statement['carried']] as $title => $rows) {
                if ($rows === []) {
                    continue;
                }
                $line([]);
                $line([$title]);
                foreach ($rows as $row) {
                    $line([$row['label'], $money($row['amount'])]);
                }
            }
            fclose($handle);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename));

        return $response;
    }

    /** @param Care[] $cares */
    public function pdf(MonthlyPayment $payment, array $cares): string
    {
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->twig->render('monthly_paiement/export_pdf.html.twig', [
            'payment' => $payment,
            'statement' => $this->statement($payment, $cares),
            'currency' => $this->settings->currency(),
        ]));
        $dompdf->setPaper('A4');
        $dompdf->render();

        return $dompdf->output();
    }
}
