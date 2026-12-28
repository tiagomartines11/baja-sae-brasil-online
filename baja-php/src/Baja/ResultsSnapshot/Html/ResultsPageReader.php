<?php
declare(strict_types=1);

namespace Baja\ResultsSnapshot\Html;

/**
 * Reads what a results page shows, and nothing else.
 *
 * prova.php prints one table of teams, or none: a page with no data shows a
 * "not yet" picture.
 *
 * The menu, the header, the footer, the scripts and the stylesheets are
 * ignored, so a change to any of them gives no snapshot difference.
 */
final class ResultsPageReader
{
    /**
     * @return list<array<string, mixed>> every <table> on the page, in page order
     */
    public static function tables(string $html): array
    {
        $document = new HtmlDocument($html);
        $extractor = new TableExtractor($document);
        $tables = [];
        foreach ($document->query('//table[not(ancestor::table)]') as $table) {
            $tables[] = $extractor->extract($table);
        }
        return $tables;
    }
}
