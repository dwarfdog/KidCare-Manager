<?php

namespace App\Service;

use App\Entity\Nanny;
use App\Entity\User;
use App\Repository\CareRepository;
use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Twig\Environment;

final class KidCareReportService
{
    public function __construct(private readonly CareRepository $cares, private readonly KidCarePaymentLedger $ledger, private readonly ApplicationSettings $settings, private readonly Environment $twig) {}

    /**
     * Gardes facturables d'une periode. Les montants suivent la regle des paiements: le montant d'une garde
     * est exact (3,325 pour 1,33 h a 2,50) et chaque mois est arrondi une seule fois, au centime; le total
     * d'une periode est la somme de ses mois.
     *
     * @return array{rows: array<int, array<string, mixed>>, summary: array<string, float|int>, byMonth: array<int, array{month: string, hours: float, meals: int, amount: float}>}
     */
    public function build(User $user, \DateTimeInterface $from, \DateTimeInterface $to, ?Nanny $nanny = null, ?\App\Entity\BankHouseholdMember $child = null): array
    {
        $rows = [];
        $summary = ['hours' => 0.0, 'meals' => 0, 'amount' => 0.0];
        $monthly = [];
        $groups = [];
        foreach ($this->cares->findBillableForReport($user, $from, $to, $nanny) as $care) {
            if ($child !== null && $care->getMember() !== $child) {
                continue;
            }
            $rows[] = [
                'care' => $care,
                'nanny' => $care->getNannyDisplayName(),
                'child' => $care->getMember()?->getName() ?? '',
                'amount' => $this->ledger->exactCareAmount($user, $care),
                'status' => $care->isRealized() ? 'Réalisée' : 'Annulée, rémunérée',
            ];
            $summary['hours'] += $care->getHoursCount();
            $summary['meals'] += $care->getMealsCount();
            $month = (string) $care->getMonth();
            $monthly[$month] ??= ['month' => $month, 'hours' => 0.0, 'meals' => 0, 'amount' => 0.0];
            $monthly[$month]['hours'] += $care->getHoursCount();
            $monthly[$month]['meals'] += $care->getMealsCount();
            // Une nounou detachee garde sa cle sur la garde: ses mois restent distincts de ceux des autres.
            $groups[$month][$care->getNanny()?->getPublicId() ?? (string) $care->getNannySnapshotKey()][] = $care;
        }
        foreach ($groups as $month => $byNanny) {
            foreach ($byNanny as $cares) {
                $monthly[$month]['amount'] += $this->ledger->total($user, $cares);
            }
        }
        ksort($monthly);
        foreach ($monthly as &$m) {
            $m['hours'] = round((float) $m['hours'], 2);
            $m['amount'] = round((float) $m['amount'], 2);
            $summary['amount'] += $m['amount'];
        }
        unset($m);
        $summary['hours'] = round((float) $summary['hours'], 2);
        $summary['amount'] = round((float) $summary['amount'], 2);
        $byMonth = array_values($monthly);

        return compact('rows', 'summary', 'byMonth');
    }

    /**
     * Bilan par annee civile et par nounou. Chaque annee est comparee a la precedente a periode egale:
     * l'annee en cours, arretee a aujourd'hui, est comparee a la meme periode de l'annee d'avant.
     *
     * @return list<array{nanny: string, years: list<array{year: int, partial: bool, hours: float, meals: int, amount: float, previous: ?array{hours: float, amount: float}, hoursChange: ?float, amountChange: ?float}>}>
     */
    public function annual(User $user, ?Nanny $nanny = null, ?\App\Entity\BankHouseholdMember $child = null, ?\DateTimeImmutable $today = null): array
    {
        $today = ($today ?? new \DateTimeImmutable('today'))->setTime(0, 0);
        $currentYear = (int) $today->format('Y');
        $cut = $today->format('m-d');
        $data = [];
        foreach ($this->cares->findBillableForReport($user, new \DateTimeImmutable('2000-01-01'), $today, $nanny) as $care) {
            if ($child !== null && $care->getMember() !== $child) {
                continue;
            }
            $year = (int) $care->getDate()->format('Y');
            $month = (string) $care->getMonth();
            $key = $care->getNanny()?->getPublicId() ?? (string) $care->getNannySnapshotKey();
            $data[$key] ??= ['nanny' => $care->getNannyDisplayName(), 'years' => []];
            $data[$key]['years'][$year] ??= ['hours' => 0.0, 'meals' => 0, 'hoursToDate' => 0.0, 'months' => [], 'monthsToDate' => []];
            $data[$key]['years'][$year]['hours'] += $care->getHoursCount();
            $data[$key]['years'][$year]['meals'] += $care->getMealsCount();
            $data[$key]['years'][$year]['months'][$month][] = $care;
            if ($care->getDate()->format('m-d') <= $cut) {
                $data[$key]['years'][$year]['hoursToDate'] += $care->getHoursCount();
                $data[$key]['years'][$year]['monthsToDate'][$month][] = $care;
            }
        }
        // Meme arrondi que les paiements: mois par mois.
        $sum = fn (array $months): float => round(array_sum(array_map(fn (array $cares): float => $this->ledger->total($user, $cares), $months)), 2);
        $result = [];
        foreach ($data as $entry) {
            krsort($entry['years']);
            $years = [];
            foreach ($entry['years'] as $year => $totals) {
                $partial = $year === $currentYear;
                $before = $entry['years'][$year - 1] ?? null;
                $amount = $sum($totals['months']);
                $previous = $before === null ? null : ['hours' => round($partial ? $before['hoursToDate'] : $before['hours'], 2), 'amount' => $sum($partial ? $before['monthsToDate'] : $before['months'])];
                $years[] = [
                    'year' => $year,
                    'partial' => $partial,
                    'hours' => round($totals['hours'], 2),
                    'meals' => $totals['meals'],
                    'amount' => $amount,
                    'previous' => $previous,
                    'hoursChange' => $previous !== null && $previous['hours'] > 0 ? round(($totals['hours'] - $previous['hours']) / $previous['hours'] * 100, 1) : null,
                    'amountChange' => $previous !== null && $previous['amount'] > 0 ? round(($amount - $previous['amount']) / $previous['amount'] * 100, 1) : null,
                ];
            }
            $result[] = ['nanny' => $entry['nanny'], 'years' => $years];
        }

        return $result;
    }

    public function csv(array $report, string $filename): StreamedResponse
    {
        $response = new StreamedResponse(function () use ($report): void { $h = fopen('php://output', 'w'); fwrite($h, "\xEF\xBB\xBF"); TabularExport::csv($h, ['Date','Nounou','Enfant','Début','Fin','Heures','Repas','État','Montant']); foreach ($report['rows'] as $row) { $c=$row['care']; TabularExport::csv($h, [$c->getDate()->format('Y-m-d'),$row['nanny'],$row['child'],$c->getStartTime()->format('H:i'),$c->getEndTime()->format('H:i'),$c->getHoursCount(),$c->getMealsCount(),$row['status'],$row['amount']]); } fclose($h); });
        $response->headers->set('Content-Type','text/csv; charset=UTF-8'); $response->headers->set('Content-Disposition',$response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT,$filename.'.csv')); return $response;
    }

    public function xlsx(array $report, string $filename): StreamedResponse
    {
        $spreadsheet = new Spreadsheet(); $sheet = $spreadsheet->getActiveSheet(); $sheet->fromArray(['Date','Nounou','Enfant','Début','Fin','Heures','Repas','État','Montant'], null, 'A1'); $line=2;
        foreach ($report['rows'] as $row) { $c=$row['care']; TabularExport::xlsx($sheet, $line++, [$c->getDate()->format('Y-m-d'),$row['nanny'],$row['child'],$c->getStartTime()->format('H:i'),$c->getEndTime()->format('H:i'),$c->getHoursCount(),$c->getMealsCount(),$row['status'],$row['amount']]); }
        $response = new StreamedResponse(static function () use ($spreadsheet): void { (new Xlsx($spreadsheet))->save('php://output'); }); $response->headers->set('Content-Type','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); $response->headers->set('Content-Disposition',$response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT,$filename.'.xlsx')); return $response;
    }

    public function pdf(array $report, \DateTimeInterface $from, \DateTimeInterface $to, ?Nanny $nanny): string
    {
        $options = new Options(); $options->set('isRemoteEnabled', false); $options->set('defaultFont','DejaVu Sans'); $pdf = new Dompdf($options);
        $pdf->loadHtml($this->twig->render('report/kidcare_pdf.html.twig', ['report'=>$report,'from'=>$from,'to'=>$to,'nanny'=>$nanny,'currency'=>$this->settings->currency()])); $pdf->setPaper('A4','landscape'); $pdf->render(); return $pdf->output();
    }
}
