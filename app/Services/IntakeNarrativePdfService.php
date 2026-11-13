<?php

namespace App\Services;

use App\Models\PatientIntake;

/**
 * Paragraph (narrative) version of the intake PDF.
 *
 * Role: analyse the filled data of the intake form PDF and generate a new PDF
 * where every section is written as paragraphs. Values taken from the form are
 * shown in bold.
 *
 * Flow:
 *   1. Read the same filled data the form PDF shows (IntakePdfService::sectionsHtml()).
 *   2. Turn each section into plain "Label | Value" text.
 *   3. Ask OpenAI to rewrite each section as paragraphs, wrapping recorded values in **bold**.
 *   4. Render the paragraphs as HTML for dompdf.
 *
 * OpenAI answers are cached per intake in storage/app/intake-narratives and are
 * reused until the intake data changes (or refresh is requested).
 */
class IntakeNarrativePdfService
{
    private const SECTION_TITLES = [
        1  => 'Demographic Details',
        2  => 'Personal, Pregnancy, Birth and Perinatal History',
        3  => 'Past Medical and Surgical History',
        4  => 'Current Medical History',
        5  => 'Developmental Milestones',
        6  => 'Family and Pedigree History',
        7  => 'Child Routine and Daily Living Skills',
        8  => 'Toileting Assessment',
        9  => 'Fine Motor Skills',
        10 => 'Speech, Language and Oromotor Assessment',
        11 => 'Social and Play History',
        12 => 'Cognitive and Academic Assessment',
        13 => 'Clinical Therapy Plan and Final Impression',
    ];

    /** Bump when the prompt changes so saved narratives are rewritten. */
    private const PROMPT_VERSION = 'v2';

    private PatientIntake $intake;
    private string $logoData;

    public function __construct(PatientIntake $intake, string $logoData = '')
    {
        $this->intake = $intake;
        $this->logoData = $logoData;
    }

    /* ── 1 + 2. Filled form data as plain text ─────────────── */

    /** @return array<int,string> section number => "Label | Value" lines */
    public function sourceSections(): array
    {
        $form = new IntakePdfService($this->intake);
        $out = [];
        foreach ($form->sectionsHtml() as $num => $html) {
            $out[$num] = $this->htmlToText($html);
        }
        return $out;
    }

    private function htmlToText(string $html): string
    {
        $html = preg_replace('#<(style|script)\b[^>]*>.*?</\1>#is', '', $html);
        $html = preg_replace('/\s+/u', ' ', $html); // source newlines are layout only
        $html = preg_replace('#</t[dh]>#i', ' | ', $html);
        $html = preg_replace('#</tr>|<br\s*/?>|</p>|</div>|</li>|</h\d>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Drop badge/emoji icons (✓ ⚠ ✗ 📌 …) that the form PDF uses for decoration
        $text = preg_replace('/[\x{2190}-\x{2BFF}\x{1F000}-\x{1FFFF}\x{FE0F}]/u', '', $text);

        $lines = [];
        foreach (preg_split('/\R/', $text) as $line) {
            $line = trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $line));
            $line = trim($line, " |");
            $line = preg_replace('/(\s*\|\s*)+/', ' | ', $line);
            // Skip the form's signature/footer lines (footer has a "Generated on" timestamp)
            if (preg_match('/Signature & Date$|Confidential Medical Record|Generated on/i', $line)) {
                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        // First line is the section number/title from the form header — drop it.
        array_shift($lines);
        return implode("\n", $lines);
    }

    /* ── 3. OpenAI ─────────────────────────────────────────── */

    /**
     * Saved report for the current form data. The file name is a fingerprint of the
     * filled data, so it acts as the "changed" flag: any form edit gives a new
     * fingerprint, and the next download asks OpenAI again. No DB column needed.
     */
    private function cacheFile(array $source, string $model): string
    {
        return storage_path('app/intake-narratives') . '/' . $this->intake->id . '-'
            . md5(self::PROMPT_VERSION . $model . json_encode($source)) . '.json';
    }

    /** True when a saved report matches the current form data (download is instant, no AI call). */
    public function isReady(): bool
    {
        return is_file($this->cacheFile($this->sourceSections(), env('OPENAI_MODEL', 'gpt-4o-mini')));
    }

    /** @return array<int,array{title:string,paragraphs:string[]}> */
    public function narrative(bool $refresh = false): array
    {
        $source = $this->sourceSections();
        $model = env('OPENAI_MODEL', 'gpt-4o-mini');
        $cacheFile = $this->cacheFile($source, $model);
        $dir = dirname($cacheFile);

        if (! $refresh && is_file($cacheFile)) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && $cached) {
                return $cached;
            }
        }

        $sections = $this->callOpenAi($source, $model);

        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        // Remove this intake's older reports (made from data that has since changed)
        foreach (glob($dir . '/' . $this->intake->id . '-*.json') ?: [] as $old) {
            @unlink($old);
        }
        $json = json_encode($sections, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (@file_put_contents($cacheFile, $json) === false) {
            // Not fatal, but every download would call OpenAI again — make it visible in the logs.
            app('log')->warning("Intake narrative could not be saved to {$dir}; check folder write permission.");
        }

        return $sections;
    }

    private function callOpenAi(array $source, string $model): array
    {
        $apiKey = env('OPENAI_API_KEY');
        if (! $apiKey) {
            throw new \RuntimeException('OPENAI_API_KEY is not set in the backend .env file');
        }

        $input = '';
        foreach ($source as $num => $text) {
            $input .= "### SECTION {$num}: " . self::SECTION_TITLES[$num] . "\n{$text}\n\n";
        }

        $system = <<<'TXT'
You convert a child-development clinic's filled intake form into a paragraph-based clinical assessment report.

Rules:
- Write each section as flowing, formal, third-person clinical prose (1 to 3 paragraphs per section).
- Use ONLY the information in the form. Do not add findings, diagnoses, interpretations or recommendations.
- Keep every recorded value, including "N/A", "None" and not-documented entries. Empty values must also be bold and written exactly as **N/A** or **Not Documented** (e.g. "Birth weight is recorded as **N/A**."), never reworded as "no information".
- Wrap every value that comes from the form in double asterisks for bold, e.g. "The father is recorded as **Hirenkumar Patel**, with occupation listed as **developer**." Bold only the filled values, never the labels or your own words.
- Copy values exactly as recorded (spelling, numbers, phone numbers, emails, dates). You may write names and ALL-CAPS status words in normal capitalisation (e.g. "NORMAL" -> "normal").
- Where entries look inconsistent, report them as recorded and note that the source does not clarify.
- For milestone rows, mention the expected age range together with the recorded status.
- Do not use markdown other than **bold**. No headings, no bullet points.

Return JSON only, in this shape:
{"sections":[{"number":1,"paragraphs":["...","..."]}, ...]}
Include every section number given in the input, in order.
TXT;

        $payload = json_encode([
            'model'           => $model,
            'temperature'     => 0.2,
            'max_tokens'      => 8000,
            'response_format' => ['type' => 'json_object'],
            'messages'        => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => "Patient intake form data:\n\n" . $input],
            ],
        ], JSON_UNESCAPED_UNICODE);

        $ch = curl_init('https://api.openai.com/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT        => 240,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
            ],
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new \RuntimeException('OpenAI request failed: ' . $curlError);
        }
        $body = json_decode((string) $raw, true);
        if ($status !== 200) {
            throw new \RuntimeException('OpenAI request failed: ' . ($body['error']['message'] ?? "HTTP {$status}"));
        }

        $content = $body['choices'][0]['message']['content'] ?? '';
        $data = json_decode($content, true);

        if (! is_array($data) || empty($data['sections']) || ! is_array($data['sections'])) {
            throw new \RuntimeException('OpenAI returned an unexpected response');
        }

        $byNum = [];
        foreach ($data['sections'] as $s) {
            $num = (int) ($s['number'] ?? 0);
            $paras = array_values(array_filter(array_map('strval', (array) ($s['paragraphs'] ?? [])), 'strlen'));
            if (isset(self::SECTION_TITLES[$num]) && $paras) {
                $byNum[$num] = $paras;
            }
        }

        $sections = [];
        foreach (self::SECTION_TITLES as $num => $title) {
            $sections[$num] = [
                'title'      => $title,
                'paragraphs' => $byNum[$num] ?? ['No information was documented for this section.'],
            ];
        }
        return $sections;
    }

    /* ── 4. HTML for dompdf ────────────────────────────────── */

    private function e(mixed $v, string $fallback = 'N/A'): string
    {
        $v = ($v === null || $v === '') ? $fallback : (string) $v;
        return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    }

    private function fmtDate(mixed $date): string
    {
        if (! $date) return 'N/A';
        $ts = $date instanceof \DateTimeInterface ? $date->getTimestamp() : strtotime((string) $date);
        return $ts ? date('d M Y', $ts) : 'N/A';
    }

    /** Values that mean "nothing was filled in" — printed as a write-in line in the fillable version. */
    private function isEmptyValue(string $v): bool
    {
        $v = strtolower(trim(html_entity_decode($v, ENT_QUOTES, 'UTF-8'), " .\t"));
        return $v === '' || (bool) preg_match('/^(n\/?a|-+|not documented|not recorded|none documented|not specified|not provided|n\/a\s*\/\s*n\/a)$/', $v);
    }

    private function blankLine(int $width = 140): string
    {
        return '<span class="blank" style="width:' . $width . 'px;">&nbsp;</span>';
    }

    /**
     * Escape text and turn **value** into <strong>value</strong>.
     * Fillable version: empty values become a blank line to write on after printing.
     */
    private function richText(string $text, bool $blanks = false): string
    {
        $html = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $html = preg_replace_callback('/\*\*(.+?)\*\*/s', function ($m) use ($blanks) {
            if ($blanks && $this->isEmptyValue($m[1])) {
                return $this->blankLine();
            }
            return '<strong>' . $m[1] . '</strong>';
        }, $html);
        return str_replace('**', '', $html);
    }

    /** Header box value: bold, or a blank line in the fillable version when empty. */
    private function metaValue(string $escaped, bool $blanks): string
    {
        return ($blanks && $this->isEmptyValue($escaped)) ? $this->blankLine(90) : '<strong>' . $escaped . '</strong>';
    }

    /**
     * @param bool $blanks Version 3 (fillable): empty fields print as blank lines for handwriting.
     */
    public function buildHtml(bool $refresh = false, bool $blanks = false): string
    {
        $sections = $this->narrative($refresh);
        $i = $this->intake;

        $name   = $this->e($i->child_name ?? $i->patient->patient_name ?? 'Patient');
        $record = '#INK-' . str_pad((string) ($i->id ?? 0), 4, '0', STR_PAD_LEFT);
        $age    = $i->age ? $this->e($i->age) . ' yrs' : 'N/A';

        $logo = $this->logoData
            ? '<img src="' . $this->logoData . '" style="height:70px;width:70px;" />'
            : '';

        $body = '';
        foreach ($sections as $num => $s) {
            $body .= '<div class="section"><h2>' . $num . '. ' . $this->e($s['title']) . '</h2>';
            foreach ($s['paragraphs'] as $p) {
                $body .= '<p>' . $this->richText($p, $blanks) . '</p>';
            }
            $body .= '</div>';
        }

        return '<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<title>Clinical Assessment Report &mdash; ' . $name . '</title>
<style>
    @page { margin: 40px 46px 60px 46px; }
    body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 10px; color: #1e293b; line-height: 1.6; }
    .head { text-align: center; border-bottom: 2px solid #1a3c5e; padding-bottom: 10px; }
    .clinic { font-size: 14px; font-weight: bold; color: #1a3c5e; letter-spacing: 0.5px; margin: 4px 0 8px; }
    .title { font-size: 18px; font-weight: bold; color: #0f172a; letter-spacing: 1px; margin: 0; }
    .subtitle { font-size: 9px; color: #64748b; margin: 2px 0 0; }
    .meta { width: 100%; border-collapse: collapse; margin: 14px 0 6px; background: #f0f7ff; border: 1px solid #bfdbfe; }
    .meta td { padding: 6px 10px; font-size: 9.5px; }
    .meta span { color: #64748b; }
    .section { margin-top: 14px; }
    h2 { font-size: 12px; color: #1a3c5e; margin: 0 0 4px; padding-bottom: 3px; border-bottom: 1px solid #dbeafe; page-break-after: avoid; }
    p { margin: 0 0 6px; text-align: justify; }
    strong { color: #0f172a; }
    .blank { display: inline-block; border-bottom: 1px solid #334155; height: 11px; }
    ' . ($blanks ? 'p { line-height: 2.2; } .meta td { padding: 9px 10px; } strong { text-decoration: underline; }' : '') . '
    .note { margin-top: 20px; padding: 8px 10px; background: #f8fafc; border-left: 3px solid #1a3c5e; font-size: 8.5px; color: #475569; text-align: justify; }
    .sign { margin-top: 30px; font-size: 10px; }
    .sign p { margin: 0 0 22px; }
    .foot { text-align: center; font-size: 8.5px; color: #64748b; margin-top: 10px; }
</style>
</head>
<body>
    <div class="head">
        ' . $logo . '
        <p class="clinic">HELPING HANDS CHILD DEVELOPMENT &amp; EDUCATION CENTRE</p>
        <p class="title">CLINICAL ASSESSMENT REPORT</p>
        <p class="subtitle">' . ($blanks ? 'Paragraph Version with Write-in Lines' : 'Paragraph-Based Narrative Version') . ' &bull; Confidential Patient Record</p>
    </div>

    <table class="meta">
        <tr>
            <td><span>Patient:</span> ' . $this->metaValue($name, $blanks) . '</td>
            <td><span>Record ID:</span> ' . $this->metaValue($record, $blanks) . '</td>
            <td><span>Date of Assessment:</span> ' . $this->metaValue($this->fmtDate($i->date_of_assessment), $blanks) . '</td>
        </tr>
        <tr>
            <td><span>Date of Birth:</span> ' . $this->metaValue($this->fmtDate($i->dob), $blanks) . '</td>
            <td><span>Age:</span> ' . $this->metaValue($age, $blanks) . '</td>
            <td><span>Gender:</span> ' . $this->metaValue($this->e($i->gender ? ucfirst($i->gender) : null), $blanks) . '</td>
        </tr>
    </table>

    ' . $body . '

    <div class="note">
        <strong>Documentation note:</strong> This paragraph-based report has been prepared by converting the information
        contained in the patient intake record into narrative form. The recorded information, including N/A and
        not-documented entries, has been retained. No new clinical findings, diagnosis, or treatment recommendations
        have been added. Any unclear or apparently inconsistent entries should be verified against the original record
        by the responsible clinician.
    </div>

    <div class="sign">
        <p>Clinical Assessor Signature &amp; Date: ______________________________________________</p>
        <p>Parent / Guardian Signature &amp; Date: ______________________________________________</p>
    </div>

    <div class="foot">Helping Hands Child Development &amp; Education Centre &bull; Confidential Medical Record</div>
</body>
</html>';
    }
}
