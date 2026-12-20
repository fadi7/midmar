<?php

namespace App\Services;

use TCPDF;

class CertificatePdf
{
    public function render(object $event, object $certificate): string
    {
        $pdf = new TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);
        // Enable lossless stream compression even when TCPDF disables it globally.
        (fn () => $this->compress = function_exists('gzcompress'))->call($pdf);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetAutoPageBreak(false);
        $type = self::type($certificate->type);
        $issuer = self::issuer($event->issuer);
        $number = self::fileCode($certificate);
        $pdf->SetTitle("{$type} – {$certificate->recipient} – {$event->name}");
        $pdf->SetAuthor($issuer);
        $pdf->SetSubject("{$type} باسم {$certificate->recipient} عن فعالية {$event->name}، صادرة عن {$issuer} بتاريخ {$certificate->issue_date}، رقم الشهادة {$number}");
        $pdf->SetKeywords(implode(', ', [$type, $certificate->recipient, $event->name, $issuer, $certificate->issue_date, $number]));
        $pdf->setViewerPreferences(['DisplayDocTitle' => true]);
        $pdf->AddPage();

        $period = $event->starts_on === $event->ends_on
            ? $event->starts_on
            : $event->starts_on.' – '.$event->ends_on;
        $this->renderFramedCertificate($pdf, $event, $certificate, $period);

        return $pdf->Output('', 'S');
    }

    private function renderFramedCertificate(TCPDF $pdf, object $event, object $certificate, string $period): void
    {
        $issuer = $event->issuer === 'center' ? 'center' : 'federation';
        $type = match ($certificate->type) {
            'merit' => 'merit',
            'follow_up' => 'follow_up',
            default => 'participation',
        };
        $template = resource_path("certificate-templates/{$issuer}-{$type}-framed.png");
        if (is_file($template)) {
            $pdf->Image($template, 0, 0, 297, 210);
        } else {
            // Generic placeholder frame: deployments may drop in their own
            // certificate template images (kept out of version control).
            $pdf->SetDrawColor(27, 84, 153);
            $pdf->SetLineWidth(1.2);
            $pdf->Rect(10, 10, 277, 190);
            $pdf->SetLineWidth(0.3);
            $pdf->Rect(14, 14, 269, 182);
        }
        $pdf->SetTextColor(...($issuer === 'center' ? [22, 100, 141] : [27, 84, 153]));
        $pdf->SetFont('dejavusans', '', 16);
        $this->framedField($pdf, $certificate->recipient, 132, 93.4, 141, 7);
        $this->framedField($pdf, self::country($certificate->country), 24, 93.4, 94, 7);
        $this->framedField($pdf, $event->name, 24, 105.8, 192, 7);
        $this->framedField($pdf, $event->location, 146, 118, 89, 7);
        $this->framedField($pdf, $period, 24, 118, 89, 7);
        if ($type === 'merit') {
            $this->framedField($pdf, $certificate->discipline, 152, 130.4, 99, 7);
            $this->framedField($pdf, $certificate->placement, 24, 130.4, 103, 7);
        } else {
            $this->framedField($pdf, $certificate->participation_role ?: self::defaultRole($type), 24, 130.4, 218, 7);
        }
        $pdf->SetFont('dejavusans', '', 12);
        $this->framedField($pdf, $certificate->issue_date, 210, 185.2, 48, 7);

        $pdf->write2DBarcode(route('certificates.verify', $certificate->verification_code), 'QRCODE,M', 135.5, 166.5, 26, 26, [
            'fgcolor' => [10, 37, 89],
            'bgcolor' => [255, 255, 255],
            'padding' => 0,
        ], 'N');
        $pdf->SetTextColor(10, 37, 89);
        $pdf->SetFont('dejavusans', '', 8);
        $pdf->SetXY(113.5, 196.5);
        $pdf->Cell(70, 4, implode('-', str_split($certificate->verification_code, 8)), 0, 0, 'C');
    }

    private function framedField(TCPDF $pdf, string $text, int $x, float $y, int $width, float $height): void
    {
        $pdf->MultiCell($width, $height, $text, 0, 'C', false, 0, $x, $y, true, 0, false, true, $height, 'M', true);
    }

    public static function issuer(string $issuer): string
    {
        return $issuer === 'center' ? 'المركز المنظّم' : 'المنظمة';
    }

    public static function type(string $type): string
    {
        return match ($type) {
            'merit' => 'شهادة استحقاق',
            'follow_up' => 'شهادة متابعة',
            default => 'شهادة مشاركة',
        };
    }

    /** The certificate's short reference, also its file name: the country code and its number, e.g. SY-00042. */
    public static function fileCode(object $certificate): string
    {
        return $certificate->country.'-'.str_pad((string) $certificate->id, 5, '0', STR_PAD_LEFT);
    }

    public static function defaultRole(string $type): ?string
    {
        return match ($type) {
            'participation' => 'مشارك',
            'follow_up' => 'متابع عن طريق وسائل التواصل',
            default => null,
        };
    }

    public static function country(string $country): string
    {
        return \Locale::getDisplayRegion('und_'.$country, 'ar') ?: $country;
    }
}
