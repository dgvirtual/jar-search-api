<?php

namespace App\Libraries;

use DOMDocument;
use DOMXPath;
use RuntimeException;

/**
 * Parser of the HTML that `pdftohtml` produces from a Centre of Registers
 * information journal PDF.
 */
class JournalParser
{
    /**
     * Splits a block into single journal entries.
     *
     * A republished journal marks its headings: the registry adds an
     * `(atnaujintas)` note in italics inside the bold heading
     * (`<b>3.1 Įregistruoti juridiniai asmenys<i>&#160;(atnaujintas)</i></b>`),
     * so the markers are matched as patterns, not as literal strings.
     */
    private const BLOCK_PATTERN = '/- - -<br\/>|<b>3\.2\s*Išregistruoti juridiniai asmenys\s*(?:<i>.*?<\/i>)?\s*<\/b>|<b>3\.3\s*Įregistruoti juridinių asmenų duomenų ar informacijos pakeitimai\s*(?:<i>.*?<\/i>)?\s*<\/b>/u';

    /**
     * Heading of the registration section, with or without the update note.
     */
    private const REGISTRATION_HEADING = '/<b>3\.1\s*Įregistruoti juridiniai asmenys\s*(?:<i>.*?<\/i>)?\s*<\/b>/u';

    /**
     * Parses the registration / deregistration parts of a journal.
     *
     * @return list<array<string, mixed>>
     */
    public function parseRegistrations(string $webpage): array
    {
        $endMarker = '<h1>Document Outline</h1>';
        $endPos    = strpos($webpage, $endMarker);

        if (preg_match(self::REGISTRATION_HEADING, $webpage, $matches, PREG_OFFSET_CAPTURE) !== 1 || $endPos === false) {
            throw new RuntimeException('Could not find the registration section in the journal HTML.');
        }

        $startPos = $matches[0][1] + strlen($matches[0][0]);
        $html     = substr($webpage, $startPos, $endPos - $startPos);

        $entities = [];
        foreach (preg_split(self::BLOCK_PATTERN, $html) as $block) {
            $entity = $this->parseBlock($block);

            if (! empty($entity['ja_pavadinimas']) && ! empty($entity['ja_kodas'])
                && (isset($entity['ja_reg_data']) || isset($entity['pakeit_data']) || isset($entity['isreg_data']))) {
                $entities[] = $entity;
            }
        }

        return $entities;
    }

    /**
     * Parses every entry of the whole journal, whatever section it is in.
     *
     * Sections 3.1-3.3 (registrations, deregistrations, changes) carry most of
     * the names, but an individual enterprise can also be named in the public
     * notices of 1.x/2.x or in the liquidation notices of 4.x. The block of a
     * person looks the same everywhere: `<b>NAME</b>, kodas <b>CODE</b>`
     * followed by the form, the status and the dates.
     *
     * Unlike parseRegistrations() this needs no section headings, which differ
     * between the years (and in republished journals). Only blocks that do
     * carry that name/code pair are used: in free text a name and a code need
     * not belong together.
     *
     * @return list<array<string, mixed>>
     */
    public function parseEntries(string $webpage): array
    {
        $entries = [];

        foreach (preg_split(self::BLOCK_PATTERN, $webpage) as $block) {
            // Anything in front of the pair belongs to a section heading or a
            // page footer and is not part of the entry.
            if (preg_match(
                '/<b>[^<]{2,200}<\/b>,\s*kodas(?:\s|&#160;)*<b>\d+<\/b>/u',
                $block,
                $matches,
                PREG_OFFSET_CAPTURE
            ) !== 1) {
                continue;
            }

            $entity = $this->parseBlock(substr($block, $matches[0][1]));

            if (! empty($entity['ja_pavadinimas']) && ! empty($entity['ja_kodas'])) {
                $entries[] = $entity;
            }
        }

        return $entries;
    }

    /**
     * Parses every section of a journal into notification-ready entries.
     *
     * @return list<array<string, mixed>>
     */
    public function parseAll(string $webpage): array
    {
        $journalNumber = $this->extractJournalNumber($webpage);
        $entities      = [];

        foreach ($this->sections() as $section) {
            $startPos = strpos($webpage, $section['start']);
            $endPos   = strpos($webpage, $section['end']);

            if ($startPos === false || $endPos === false) {
                throw new RuntimeException('Could not find journal section: ' . $section['end']);
            }

            $html = substr($webpage, $startPos + strlen($section['start']), $endPos - $startPos - strlen($section['start']));

            foreach (preg_split(self::BLOCK_PATTERN, $html) as $block) {
                $entity = $this->parseBlock($block);

                if (! empty($entity['ja_pavadinimas']) && ! empty($entity['ja_kodas'])) {
                    $entity['section']    = $section['title'];
                    $entity['content']    = $this->normalizeBlock($block);
                    $entity['journal_no'] = $journalNumber;
                    $entities[]           = $entity;
                }
            }
        }

        return $entities;
    }

    /**
     * Reads the journal number out of the journal HTML.
     */
    public function extractJournalNumber(string $html): ?string
    {
        if (preg_match('/Nr\.(\d{4}-\d{3})<br\/>/', $html, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Reads the list of journals from the registry publications page.
     *
     * @return array<string, string> oid => date, oldest first
     */
    public function journalList(string $html): array
    {
        $dom = new DOMDocument();
        @$dom->loadHTML($html);
        $xpath = new DOMXPath($dom);

        $entries = [];
        foreach ($xpath->query('//tr') as $row) {
            $dateNode = $xpath->query('.//td[1]', $row)->item(0);
            $journalNumberNode = $xpath->query('.//td[2]', $row)->item(0);
            $linkNode = $xpath->query('.//td[3]/a', $row)->item(0);

            if ($dateNode === null || $journalNumberNode === null || $linkNode === null) {
                continue;
            }

            $date = substr(trim($dateNode->nodeValue), 0, 10);
            preg_match('/oid=(\d+)/', $linkNode->getAttribute('href'), $matches);

            if (! empty($matches[1])) {
                $entries[$matches[1]] = $date;
            }

            // Stop at the first day of the month.
            if (substr($date, -2) === '01') {
                break;
            }
        }

        return array_reverse($entries);
    }

    /**
     * Reads one page of the registry publications index (publications.do).
     *
     * The page lists the journals newest first, 100 per page with
     * `pageSize=100`.
     *
     * @return list<array{oid: int, published_on: string, number: string}>
     */
    public function publicationIndex(string $html): array
    {
        $dom = new DOMDocument();
        @$dom->loadHTML($html);
        $xpath = new DOMXPath($dom);

        $rows = [];
        foreach ($xpath->query('//table[contains(@class, "list")]//tr') as $row) {
            $dateNode   = $xpath->query('./td[1]', $row)->item(0);
            $numberNode = $xpath->query('./td[2]', $row)->item(0);
            $linkNode   = $xpath->query('./td[3]/a', $row)->item(0);

            if ($dateNode === null || $numberNode === null || $linkNode === null) {
                continue;
            }

            if (! preg_match('/oid=(\d+)/', $linkNode->getAttribute('href'), $matches)) {
                continue;
            }

            // The date cell of a republished journal carries a note as well:
            // "2018-06-21 (atnaujintas 2018-06-22 10:58)".
            $date   = substr(trim($dateNode->nodeValue), 0, 10);
            $number = trim($numberNode->nodeValue);

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || $number === '') {
                continue;
            }

            $rows[] = [
                'oid'          => (int) $matches[1],
                'published_on' => $date,
                'number'       => $number,
            ];
        }

        return $rows;
    }

    /**
     * Extracts the fields of one journal block.
     *
     * @return array<string, mixed>
     */
    private function parseBlock(string $block): array
    {
        $block = $this->normalizeBlock($block);
        $entity = [];

        if (preg_match('/<b>(.*?)<\/b>/', $block, $matches)) {
            $entity['ja_pavadinimas'] = str_replace('&#34;', '"', strip_tags($matches[1]));
        }

        if (preg_match('/kodas(?:\s)*<b>(\d+)<\/b>/', $block, $matches)) {
            $entity['ja_kodas'] = (int) $matches[1];
        }

        if (preg_match('/Teisinė(?:\s)*forma:\s*([^.]*)\./', $block, $matches)) {
            $entity['forma'] = str_replace('  ', ' ', trim($matches[1]));
        }

        if (preg_match('/Teisinis(?:\s)*statusas:\s*([^.]*)\./', $block, $matches)) {
            $entity['statusas'] = str_replace(['<br/>', '  '], ['', ' '], trim($matches[1]));
        }

        if (preg_match('/Buveinės(?:\s)*adresas:\s*([^<]*)/', $block, $matches)) {
            $entity['adresas'] = trim($matches[1]);
        }

        if (preg_match('/\bPakeitimų(?:\s)*įregistravimo(?:\s)*data:(?:\s)*(\d{4}-\d{2}-\d{2})/u', $block, $matches)) {
            $entity['pakeit_data'] = $matches[1];
        }

        if (preg_match('/\bĮregistravimo(?:\s)*data:(?:\s)*(\d{4}-\d{2}-\d{2})/u', $block, $matches)) {
            $entity['ja_reg_data'] = $matches[1];
        }

        if (preg_match('/\bIšregistravimo(?:\s)*data:(?:\s)*(\d{4}-\d{2}-\d{2})/u', $block, $matches)) {
            $entity['isreg_data'] = $matches[1];
        }

        return $entity;
    }

    /**
     * Normalises the whitespace and the leftover section markers of a block.
     */
    private function normalizeBlock(string $block): string
    {
        $block = preg_replace('/^.*Išregistruoti juridiniai asmenys.*$/m', '', $block);
        $block = preg_replace('/^.*juridinių asmenų duomenų ar informacijos pakeitimai.*$/m', '', $block);
        $block = str_replace('&#160;', ' ', $block);
        $block = preg_replace('/\s+/', ' ', $block);

        return str_replace(["\r\n", "\r"], "\n", $block);
    }

    /**
     * Section markers of the information journal.
     *
     * @return list<array{start: string, end: string, title: string}>
     */
    private function sections(): array
    {
        $sections = [
            ['1.1 Atskyrimas', '1.2 Dalyvių susirinkimo sušaukimas', '1. Juridinių asmenų vieši pranešimai'],
            ['1.2 Dalyvių susirinkimo sušaukimas', '1.3 Europos bendrovės, Europos kooperatinės bendrovės buveinės perkėlimas', '1. Juridinių asmenų vieši pranešimai'],
            ['1.3 Europos bendrovės, Europos kooperatinės bendrovės buveinės perkėlimas', '1.4 Kapitalo mažinimas', '1. Juridinių asmenų vieši pranešimai'],
            ['1.4 Kapitalo mažinimas', '1.5 Likvidavimas', '1. Juridinių asmenų vieši pranešimai'],
            ['1.5 Likvidavimas', '1.6 Materialiųjų akcijų ar akcijų sertifikatų negrąžinimas, sunaikinimas, praradimas', '1. Juridinių asmenų vieši pranešimai'],
            ['1.6 Materialiųjų akcijų ar akcijų sertifikatų negrąžinimas, sunaikinimas, praradimas', '1.7 Pagal Vertybinių popierių įstatymo nustatytus reikalavimus skelbiami vieši pranešimai', '1. Juridinių asmenų vieši pranešimai'],
            ['1.7 Pagal Vertybinių popierių įstatymo nustatytus reikalavimus skelbiami vieši pranešimai', '1.8 Pasiūlymas pirmumo teise įsigyti akcijų, konvertuojamųjų obligacijų', '1. Juridinių asmenų vieši pranešimai'],
            ['1.8 Pasiūlymas pirmumo teise įsigyti akcijų, konvertuojamųjų obligacijų', '1.9 Pavadinimo keitimas', '1. Juridinių asmenų vieši pranešimai'],
            ['1.9 Pavadinimo keitimas', '1.10 Pertvarkymas', '1. Juridinių asmenų vieši pranešimai'],
            ['1.10 Pertvarkymas', '1.11 Reorganizavimas (jungimas, skaidymas)', '1. Juridinių asmenų vieši pranešimai'],
            ['1.11 Reorganizavimas (jungimas, skaidymas)', '1.12 Užsienio juridinio asmens filialų ir atstovybių viešas pranešimas', '1. Juridinių asmenų vieši pranešimai'],
            ['1.12 Užsienio juridinio asmens filialų ir atstovybių viešas pranešimas', '1.13 Valdymo (holdingo) Europos bendrovės steigimo sąlygų projekto paskelbimas', '1. Juridinių asmenų vieši pranešimai'],
            ['1.13 Valdymo (holdingo) Europos bendrovės steigimo sąlygų projekto paskelbimas', '1.14 Juridinio asmens pranešimas apie kolegialaus organo nario atranką', '1. Juridinių asmenų vieši pranešimai'],
            ['1.14 Juridinio asmens pranešimas apie kolegialaus organo nario atranką', '1.15 Informacija apie obligacijų savininkų patikėtinį ir sutarties dėl obligacijų savininkų interesų', '1. Juridinių asmenų vieši pranešimai'],
            ['1.15 Informacija apie obligacijų savininkų patikėtinį ir sutarties dėl obligacijų savininkų interesų', '1.16 Obligacijų savininkų susirinkimo sušaukimas', '1. Juridinių asmenų vieši pranešimai'],
            ['1.16 Obligacijų savininkų susirinkimo sušaukimas', '1.17 Kiti pranešimai', '1. Juridinių asmenų vieši pranešimai'],
            ['1.17 Kiti pranešimai', '2.1 Pranešimai apie numatomą buveinės išregistravimą patalpų savininko prašymu', '1. Juridinių asmenų vieši pranešimai'],
            ['2.1 Pranešimai apie numatomą buveinės išregistravimą patalpų savininko prašymu', '2.2 Pranešimai apie pasiūlymą įsigyti bendrovės akcijų, pasinaudojant pirmumo teise', '2. Registro tvarkytojo pranešimai'],
            ['2.2 Pranešimai apie pasiūlymą įsigyti bendrovės akcijų, pasinaudojant pirmumo teise', '2.3 Pranešimai apie pasiūlymą įsigyti bendrovės konvertuojamųjų obligacijų, pasinaudojant', '2. Registro tvarkytojo pranešimai'],
            ['2.3 Pranešimai apie pasiūlymą įsigyti bendrovės konvertuojamųjų obligacijų, pasinaudojant', '2.4 Pranešimai apie sprendimą sumažinti įstatinį kapitalą', '2. Registro tvarkytojo pranešimai'],
            ['2.4 Pranešimai apie sprendimą sumažinti įstatinį kapitalą', '3.1 Įregistruoti juridiniai asmenys', '2. Registro tvarkytojo pranešimai'],
            ['3.1 Įregistruoti juridiniai asmenys', '3.2 Išregistruoti juridiniai asmenys', '3. Registro tvarkytojo skelbimai'],
            ['3.2 Išregistruoti juridiniai asmenys', '3.3 Įregistruoti juridinių asmenų duomenų ar informacijos pakeitimai', '3. Registro tvarkytojo skelbimai'],
            ['3.3 Įregistruoti juridinių asmenų duomenų ar informacijos pakeitimai', '4.1 Pranešimai apie numatomą inicijuoti juridinio asmens likvidavimą', '3. Registro tvarkytojo skelbimai'],
            ['4.1 Pranešimai apie numatomą inicijuoti juridinio asmens likvidavimą', '4.2 Skelbimai apie juridinio asmens teisinio statuso &#34;Inicijuojamas likvidavimas&#34; įregistravimą', '4. Registro tvarkytojo skelbimai apie juridinio asmens likvidavimą Registro tvarkytojo iniciatyva'],
            ['4.2 Skelbimai apie juridinio asmens teisinio statuso &#34;Inicijuojamas likvidavimas&#34; įregistravimą', '4.3 Skelbimai apie juridinio asmens teisinio statuso &#34;Likviduojamas&#34; įregistravimą', '4. Registro tvarkytojo skelbimai apie juridinio asmens likvidavimą Registro tvarkytojo iniciatyva'],
            ['4.3 Skelbimai apie juridinio asmens teisinio statuso &#34;Likviduojamas&#34; įregistravimą', '4.4 Skelbimai apie išregistruotus juridinius asmenis', '4. Registro tvarkytojo skelbimai apie juridinio asmens likvidavimą Registro tvarkytojo iniciatyva'],
            ['4.4 Skelbimai apie išregistruotus juridinius asmenis', '<h1>Document Outline</h1>', '4. Registro tvarkytojo skelbimai apie juridinio asmens likvidavimą Registro tvarkytojo iniciatyva'],
        ];

        return array_map(static fn (array $section): array => [
            'start' => '<b>' . $section[0] . '</b>',
            'end'   => $section[1] === '<h1>Document Outline</h1>' ? $section[1] : '<b>' . $section[1] . '</b>',
            'title' => $section[2] . ': ' . $section[0],
        ], $sections);
    }
}
