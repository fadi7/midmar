<?php

namespace App\Services;

use App\Support\VerificationLink;
use setasign\Fpdi\FpdiException;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\Tcpdf\Fpdi;
use TCPDF;

/** Prints the registration number, date and verification QR code on the first page of a PDF. */
class PdfStamper
{
    /** @throws FpdiException when the source PDF cannot be read */
    public function stamp(string $source, object $reservation): string
    {
        if (($reservation->stamp_mode ?? 'ar') === 'none') {
            return $source;
        }

        $pdf = new Fpdi;
        // TCPDF 6.11's setCompression() always turns compression off, which left the QR code (about a
        // thousand drawn squares) and the font uncompressed and added ~110 KB per document.
        (fn () => $this->compress = function_exists('gzcompress'))->call($pdf);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetAutoPageBreak(false);
        $pages = $pdf->setSourceFile(StreamReader::createByString($source));
        for ($page = 1; $page <= $pages; $page++) {
            $template = $pdf->importPage($page);
            $size = $pdf->getTemplateSize($template);
            $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $pdf->useTemplate($template);
            if ($page === 1) {
                $this->stampRegistration($pdf, $reservation);
            }
        }

        return $pdf->Output('', 'S');
    }

    private function stampRegistration(TCPDF $pdf, object $reservation): void
    {
        $pdf->setRTL(true);
        $isCircular = $reservation->record_type === 'circular';
        $qrRight = $isCircular ? 194.5 : 190.5;
        $qrTop = $isCircular ? 23 : 12;
        $qrSize = $isCircular ? 18 : 29;
        $navy = [32, 45, 92];
        $pdf->write2DBarcode(
            VerificationLink::url($reservation->verification_token),
            // Level M with the short link gives a small, plain QR code that scans easily.
            'QRCODE,M', $qrRight, $qrTop, $qrSize, $qrSize,
            ['border' => false, 'padding' => 0, 'fgcolor' => $isCircular ? $navy : [25, 53, 105], 'bgcolor' => false],
            'N'
        );

        if (! $isCircular && ($reservation->stamp_mode ?? 'ar') === 'en') {
            $pdf->setRTL(false);
            $labelY = $qrTop + $qrSize + 8;
            $pdf->SetFont('helvetica', '', 8.5);
            $pdf->Text(19.5, $labelY, 'No: '.$reservation->archive_year.'/'.$reservation->registration_number);
            $pdf->Text(19.5, $labelY + 6, 'Date: '.$reservation->document_date);

            return;
        }

        // DejaVu Sans ships with TCPDF; the snapshot bundles no proprietary font.
        $pdf->SetFont('dejavusans', '', $isCircular ? 10 : 8.5);
        if ($isCircular) {
            $textX = $pdf->getPageWidth() - $qrRight + $qrSize + 0.75;
            $pdf->SetTextColor(...$navy);
            $pdf->SetDrawColor(...$navy);
            $pdf->Text($textX, $qrTop + 3, 'تعميم رقم ('.$reservation->registration_number.') لعام '.$reservation->archive_year, 0.18);
            $pdf->SetFontSize(8.5);
            $pdf->Text($textX, $qrTop + 9.5, 'بتاريخ '.str_replace('-', '/', $reservation->document_date));

            return;
        }

        $labelX = $pdf->getPageWidth() - $qrRight;
        $labelY = $qrTop + $qrSize + 3;
        $pdf->Text($labelX, $labelY, 'الرقم: '.$reservation->archive_year.'/'.$reservation->registration_number);
        $pdf->Text($labelX, $labelY + 6, 'التاريخ: '.$reservation->document_date);
    }
}
