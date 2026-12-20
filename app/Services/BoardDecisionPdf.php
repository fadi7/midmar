<?php

namespace App\Services;

use App\Support\RichText;
use Illuminate\Support\Carbon;
use TCPDF;

/** An executive board decision, optionally on the organization's letterhead image if one is deployed. */
class BoardDecisionPdf
{
    private const NAVY = [32, 45, 92];

    private const BORDER = [32, 45, 92];

    private const ROYAL = [27, 114, 204];

    private const LABEL_WIDTH = 55;

    /** Printed under the voting table and sent with the memo to the board's WhatsApp group. */
    public const VOTING_NOTE = 'يمكن التصويت بالموافقة أو عدم الموافقة في مجموعة واتساب المخصصة لذلك.';

    public const VOTES = ['pending' => 'لم يصوّت بعد', 'agree' => 'أوافق', 'disagree' => 'لا أوافق', 'abstain' => 'ممتنع'];

    /**
     * The issued decision, laid out like decision 01-2026: main details, statement, decision and the vote count.
     *
     * @param  object{decision_year: int, decision_number: int, subject: string, statement: string, decision: string, issued_at: string}  $decision
     * @param  list<object{vote: string}>  $votes
     */
    public function render(object $decision, array $votes): string
    {
        $pdf = $this->document(self::title($decision));
        $number = sprintf('%02d', $decision->decision_number);
        $this->heading($pdf, 'قرار المكتب التنفيذي للاتحاد العربي للدراجات بالتمرير');
        $this->heading($pdf, 'رقم ('.$number.') لعام '.$decision->decision_year);
        $pdf->Ln(4);

        $this->sectionHeader($pdf, 'البيانات الرئيسية');
        $this->row($pdf, 'الموضوع', $decision->subject, bold: true);
        $this->row($pdf, 'طريقة اتخاذ القرار', 'بالتمرير (عن بُعد) - '.self::title($decision));
        $this->row($pdf, 'التاريخ', Carbon::parse($decision->issued_at)->timezone(config('archive.timezone'))->format('Y/m/d'));
        $pdf->Ln(5);

        $this->section($pdf, 'البيان', $decision->issued_statement ?? $decision->statement);
        $this->section($pdf, 'القرار', $decision->decision);

        if ($votes !== []) {
            $this->votesSummary($pdf, $votes);
        }

        return $pdf->Output('', 'S');
    }

    /**
     * The memo that puts the decision to the board, laid out like memo 04-2026: the proposal, a blank voting
     * table for every member, then the configured signer's name, with optional signature/stamp images if deployed.
     *
     * @param  object{decision_year: int, decision_number: int, decided_on: string, subject: string, statement: string, proposal: string}  $decision
     * @param  list<object{honorific: string, name: string}>  $votes
     */
    public function renderBallot(object $decision, array $votes): string
    {
        // Before approval the memo is a preview: no number or date yet, and marked as a draft on every page.
        $draft = ! $decision->approved_at;
        $pdf = $this->document($draft ? 'مسودة مذكرة تصويت' : 'تصويت على '.self::title($decision), $draft, compactLists: true);
        $this->heading($pdf, $draft ? 'قرار المكتب التنفيذي رقم (__) لسنة '.now(config('archive.timezone'))->year : self::title($decision), self::ROYAL);
        $this->heading($pdf, 'بتاريخ '.($draft ? '____/__/__' : self::date($decision->decided_on)), self::ROYAL);
        $this->heading($pdf, 'بشأن '.$decision->subject, self::ROYAL);
        $pdf->Ln(3);
        // Bold text is drawn with an outline in the draw colour, which the headings left blue.
        $pdf->SetDrawColor(20, 20, 20);

        $this->font($pdf, 11, true);
        $pdf->SetTextColor(20, 20, 20);
        $pdf->Cell(0, 8, 'السادة / رئيس وأعضاء المكتب التنفيذي للاتحاد العربي للدراجات المحترمين', 0, 1, 'R');
        $this->font($pdf, 11);
        $pdf->Cell(0, 8, 'تحية طيبة وبعد ,,,', 0, 1, 'R');
        $pdf->Ln(1);

        $statement = $this->bodyHtml($decision->statement);
        if (filled(RichText::plainText($decision->proposal))) {
            $statement .= $this->bodyHtml($decision->proposal);
        }
        $statement .= '<p>وعليه، يرجى من مجلسكم الموقر التكرم بالتصويت على مشروع القرار أعلاه.</p>';

        $padding = $pdf->getCellPaddings();
        $margins = $pdf->getMargins();
        // Match the text edge of the greeting cell, including its right padding.
        $bodyRight = $margins['right'] + $padding['R'];
        $pdf->SetMargins($margins['left'], $margins['top'], $bodyRight, true);
        $pdf->SetX($bodyRight);
        $pdf->setCellPaddings($padding['L'], 0.7, $padding['R'], 0.7);
        $this->writeBodyHtml($pdf, $statement);
        $pdf->setCellPaddings($padding['L'], $padding['T'], $padding['R'], $padding['B']);
        $pdf->SetMargins($margins['left'], $margins['top'], $margins['right'], true);
        $pdf->Ln(2);

        $this->ballotTable($pdf, $votes);
        $this->font($pdf, 9);
        $pdf->SetTextColor(...self::NAVY);
        $pdf->Cell(0, 6, 'ملاحظة: '.self::VOTING_NOTE, 0, 1, 'R', false, '', 1);
        $pdf->SetTextColor(20, 20, 20);

        $this->font($pdf, 11);
        $pdf->Ln(1);
        $pdf->Cell(0, 7, 'وتفضلوا بقبول فائق الاحترام ,,,', 0, 1, 'C');
        $this->signature($pdf);

        return $pdf->Output('', 'S');
    }

    /** A blank A4 page, written right to left. */
    private function document(string $title, bool $draft = false, bool $compactLists = false): TCPDF
    {
        $pdf = new class('P', 'mm', 'A4', true, 'UTF-8', false) extends TCPDF
        {
            public bool $draft = false;

            public bool $compactLists = false;

            protected function closeHTMLTagHandler($dom, $key, $cell, $maxbottomliney = 0)
            {
                if ($this->compactLists
                    && $this->listnum === 1
                    && in_array($dom[$key]['value'], ['ul', 'ol'], true)
                    && $dom[$key - 1]['value'] === 'li'
                    && $dom[$key - 2]['value'] === 'p'
                    && ! $dom[$key - 2]['opening']
                    && ($dom[$key + 1]['value'] ?? null) === 'p'
                ) {
                    // Closing the last item's paragraph already advanced the cursor to the next line.
                    $maxbottomliney = $this->y;
                }

                return parent::closeHTMLTagHandler($dom, $key, $cell, $maxbottomliney);
            }

            public function setFont($family, $style = '', $size = null, $fontfile = '', $subset = 'default', $out = true)
            {
                // The open-source snapshot ships no proprietary Arabic font; DejaVu Sans
                // (bundled with TCPDF) is the documented fallback. Deployments may add
                // their own licensed font and point this back at it.
                if (strcasecmp((string) $family, 'jannalt') === 0) {
                    $family = 'dejavusans';
                    $fontfile = '';
                }
                parent::setFont($family, $style, $size, $fontfile, $subset, $out);
            }

            /** Each page starts with the letterhead, drawn across the whole sheet. */
            public function Header(): void
            {
                $margin = $this->getBreakMargin();
                $autoBreak = $this->getAutoPageBreak();
                $this->SetAutoPageBreak(false, 0);
                $rtl = $this->getRTL();
                $this->setRTL(false);
                $letterhead = resource_path('images/letterhead.png');
                if (is_file($letterhead)) {
                    $this->Image($letterhead, 0, 0, 210, 297, '', '', '', false, 150);
                }
                if ($this->draft) {
                    $this->SetFont('dejavusans', '', 90);
                    $this->SetTextColor(220, 60, 60);
                    $this->SetAlpha(0.12);
                    $this->StartTransform();
                    $this->Rotate(35, 105, 160);
                    $this->Text(30, 140, 'مسودة');
                    $this->StopTransform();
                    $this->SetAlpha(1);
                }
                $this->setRTL($rtl);
                $this->SetAutoPageBreak($autoBreak, $margin);
                $this->setPageMark();
            }
        };
        $pdf->draft = $draft;
        $pdf->compactLists = $compactLists;
        $pdf->SetTitle($title);
        $pdf->SetCreator('Midmar');
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(18, 52, 18);
        $pdf->SetHeaderMargin(0);
        $pdf->SetAutoPageBreak(true, 30);
        $pdf->setRTL(true);
        $pdf->setCellPaddings(3, 1.6, 3, 1.6);
        $pdf->setListIndentWidth(6);
        $pdf->setHtmlVSpace([
            'p' => [0 => ['n' => 0], 1 => ['n' => 0.2]],
            'ul' => [0 => ['n' => 0.2], 1 => ['n' => 0]],
            'ol' => [0 => ['n' => 0.2], 1 => ['n' => 0]],
            'li' => [0 => ['n' => 0], 1 => ['n' => 0]],
        ]);
        $pdf->AddPage();

        return $pdf;
    }

    public static function title(object $decision): string
    {
        return 'قرار المكتب التنفيذي رقم ('.sprintf('%02d', $decision->decision_number).') لسنة '.$decision->decision_year;
    }

    private static function date(string $date): string
    {
        return str_replace('-', '/', $date);
    }

    private function font(TCPDF $pdf, float $size, bool $bold = false): void
    {
        $pdf->SetFont('dejavusans', '', $size);
        // The font has no bold cut; a thin outline in the text colour stands in for it.
        $pdf->setTextRenderingMode($bold ? 0.25 : 0, true, false);
    }

    /** @param  array{int, int, int}  $color */
    private function heading(TCPDF $pdf, string $text, array $color = self::NAVY): void
    {
        $this->font($pdf, 12, true);
        $pdf->SetTextColor(...$color);
        $pdf->SetDrawColor(...$color);
        $pdf->Cell(0, 9, $text, 0, 1, 'C', false, '', 0, false, 'T', 'M');
        $width = min($pdf->GetStringWidth($text) + 2, 174);
        $pdf->SetLineWidth(0.35);
        $pdf->Line((210 - $width) / 2, $pdf->GetY() - 1.2, (210 + $width) / 2, $pdf->GetY() - 1.2);
    }

    private function sectionHeader(TCPDF $pdf, string $title): void
    {
        $this->font($pdf, 12);
        $pdf->SetFillColor(...self::NAVY);
        $pdf->SetDrawColor(...self::BORDER);
        $pdf->SetLineWidth(0.3);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->Cell(0, 9, $title, 1, 1, 'C', true, '', 0, false, 'T', 'M');
    }

    /** One line of the main details: a navy label beside its value. */
    private function row(TCPDF $pdf, string $label, string $value, bool $bold = false): void
    {
        $this->font($pdf, 11, $bold);
        $height = max(9, $pdf->getStringHeight(174 - self::LABEL_WIDTH, $value));
        $this->keepTogether($pdf, $height);
        $this->label($pdf, $label, $height);
        $this->font($pdf, 11, $bold);
        $pdf->SetTextColor(...($bold ? self::NAVY : [20, 20, 20]));
        $pdf->MultiCell(0, $height, $value, 1, 'R', false, 1, null, null, true, 0, false, true, $height, 'M');
    }

    private function label(TCPDF $pdf, string $label, float $height): void
    {
        $this->font($pdf, 12);
        $pdf->SetFillColor(...self::NAVY);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->MultiCell(self::LABEL_WIDTH, $height, $label, 1, 'C', true, 0, null, null, true, 0, false, true, $height, 'M');
    }

    private function section(TCPDF $pdf, string $title, string $text): void
    {
        $this->font($pdf, 11);
        $this->keepTogether($pdf, 9 + min(40, $pdf->getStringHeight(174, RichText::plainText($text))));
        $this->sectionHeader($pdf, $title);
        $this->font($pdf, 11);
        $pdf->SetTextColor(20, 20, 20);
        $pdf->setCellHeightRatio(1.6);
        $this->body($pdf, $text, 1);
        $pdf->setCellHeightRatio(1.25);
        $pdf->Ln(5);
    }

    private function body(TCPDF $pdf, string $text, int $border = 0): void
    {
        $this->font($pdf, 11);
        if (RichText::isHtml($text)) {
            $this->writeBodyHtml($pdf, $this->bodyHtml($text), $border);
        } else {
            $pdf->MultiCell(0, 0, trim($text), $border, 'R', false, 1);
        }
    }

    private function bodyHtml(string $text): string
    {
        if (! RichText::isHtml($text)) {
            return trim($text) === '' ? '' : '<p>'.nl2br(e(trim($text))).'</p>';
        }

        // Empty trailing editor paragraphs do not need space in the PDF.
        return preg_replace('~(?:\s*<p\b[^>]*>(?:\s|&nbsp;|&#160;|<br\s*/?>)*</p>|\s*<br\s*/?>)+\s*$~iu', '', RichText::sanitize($text));
    }

    private function writeBodyHtml(TCPDF $pdf, string $html, int $border = 0): void
    {
        $lineHeight = $pdf->getCellHeightRatio();
        $pdf->setCellHeightRatio(1.42);
        $html = preg_replace('/<table(?=[\s>])/i', '<table border="1" cellpadding="3"', $html);
        $paragraphIndent = $border > 0 ? 2 : 5;
        $html = '<style>p { text-indent: '.$paragraphIndent.'mm; } li p, td p, th p { text-indent: 0; }</style>'.$html;
        if ($border > 0) {
            $pdf->writeHTMLCell(0, 0, null, null, $html, $border, 1, false, true, 'R');
        } else {
            $pdf->writeHTML($html, false, false, true, false, 'R');
            $pdf->SetX($pdf->getMargins()['right']);
        }
        $pdf->setCellHeightRatio($lineHeight);
    }

    /**
     * The result as counts only: the board votes on WhatsApp and the decision does not name who voted which way.
     *
     * @param  list<object{vote: string}>  $votes
     */
    private function votesSummary(TCPDF $pdf, array $votes): void
    {
        $total = count($votes);
        $agreed = count(array_filter($votes, fn (object $vote): bool => $vote->vote === 'agree'));
        $disagreed = count(array_filter($votes, fn (object $vote): bool => $vote->vote === 'disagree'));
        $abstained = count(array_filter($votes, fn (object $vote): bool => $vote->vote === 'abstain'));
        $this->keepTogether($pdf, 40);
        $this->sectionHeader($pdf, 'نتيجة التصويت');
        $quarter = 174 / 4;
        $this->font($pdf, 11);
        $pdf->SetFillColor(232, 237, 246);
        $pdf->SetTextColor(...self::NAVY);
        $pdf->Cell($quarter, 8, 'عدد الأعضاء', 1, 0, 'C', true);
        $pdf->Cell($quarter, 8, 'الموافقون', 1, 0, 'C', true);
        $pdf->Cell($quarter, 8, 'غير الموافقين', 1, 0, 'C', true);
        $pdf->Cell($quarter, 8, 'الممتنعون', 1, 1, 'C', true);
        $this->font($pdf, 11, true);
        $pdf->SetTextColor(...self::NAVY);
        $pdf->Cell($quarter, 12, (string) $total, 1, 0, 'C');
        $pdf->SetTextColor(21, 115, 71);
        $pdf->Cell($quarter, 12, (string) $agreed, 1, 0, 'C');
        $pdf->SetTextColor(180, 35, 24);
        $pdf->Cell($quarter, 12, (string) $disagreed, 1, 0, 'C');
        $pdf->SetTextColor(100, 110, 125);
        $pdf->Cell($quarter, 12, (string) $abstained, 1, 1, 'C');

    }

    /** @param  list<object{honorific: string, name: string}>  $votes */
    private function ballotTable(TCPDF $pdf, array $votes): void
    {
        $widths = [70, 22, 22, 22, 38];
        $this->keepTogether($pdf, 8 * (count($votes) + 1));
        $this->font($pdf, 11, true);
        $pdf->SetFillColor(200, 200, 200);
        $pdf->SetDrawColor(20, 20, 20);
        $pdf->SetLineWidth(0.3);
        $pdf->SetTextColor(20, 20, 20);
        foreach (['الاسم', 'أوافق', 'لا أوافق', 'ممتنع', 'التوقيع'] as $index => $heading) {
            $pdf->Cell($widths[$index], 8, $heading, 1, $index === 4 ? 1 : 0, $index === 0 ? 'R' : 'C', true);
        }
        $this->font($pdf, 11);
        foreach ($votes as $vote) {
            $pdf->Cell($widths[0], 8, $vote->honorific.' / '.$vote->name, 1, 0, 'R', false, '', 1);
            foreach ([1, 2, 3] as $index) {
                $pdf->Cell($widths[$index], 8, '', 1, 0);
            }
            $pdf->Cell($widths[4], 8, '', 1, 1);
        }
    }

    /** The configured signer's name; signature/stamp images are drawn only if the deployment provides them. */
    private function signature(TCPDF $pdf): void
    {
        $this->keepTogether($pdf, 33);
        $top = $pdf->GetY() + 2;
        $rtl = $pdf->getRTL();
        $pdf->setRTL(false);
        $signature = resource_path('images/signature.png');
        if (is_file($signature)) {
            $pdf->Image($signature, 39, $top, 38, 0, 'PNG');
        }
        $stamp = resource_path('images/stamp.png');
        if (is_file($stamp)) {
            $pdf->Image($stamp, 86, $top + 1, 27, 27, 'PNG');
        }
        $pdf->setRTL($rtl);
        // The block sits just above the letterhead's footer, so it must not break onto a new page.
        $pdf->SetAutoPageBreak(false);
        $pdf->SetY($top + 15);
        $this->font($pdf, 12, true);
        $pdf->SetTextColor(20, 20, 20);
        $pdf->SetX(112);
        $pdf->Cell(80, 7, config('archive.board_secretary.name'), 0, 1, 'C');
        $pdf->SetX(112);
        $pdf->Cell(80, 7, config('archive.board_secretary.title'), 0, 1, 'C');
        $pdf->SetAutoPageBreak(true, 30);
    }

    /** Starts a new page when the next block would be cut by the letterhead's footer. */
    private function keepTogether(TCPDF $pdf, float $height): void
    {
        if ($pdf->GetY() + $height > $pdf->getPageHeight() - $pdf->getBreakMargin()) {
            $pdf->AddPage();
        }
    }
}
