<?php

namespace MUCRM\engine\mail;

/**
 * Versão em texto puro de um e-mail HTML, para o leitor que não mostra HTML
 * e para os filtros de spam (e-mail só com HTML pontua pior).
 *
 *   html_to_text::convert('<h1>Fatura</h1><p>Total: <b>R$ 10,00</b></p>');
 *   // "Fatura\n\nTotal: R$ 10,00"
 */
final class html_to_text
{
    public static function convert(string $html): string
    {
        // Partes que não são conteúdo.
        $html = (string) preg_replace('#<(head|style|script|title)\b[^>]*>.*?</\1\s*>#is', '', $html);
        $html = (string) preg_replace('#<!--.*?-->#s', '', $html);

        // Link: "texto (endereço)", a não ser que o texto já seja o endereço.
        $html = (string) preg_replace_callback(
            '#<a\b[^>]*?href\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a\s*>#is',
            static function (array $match): string {
                $url  = html_entity_decode(trim($match[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $text = trim(strip_tags($match[3]));

                if ($url === '' || str_starts_with($url, '#') || str_starts_with(strtolower($url), 'javascript:')) {
                    return $text;
                }

                if (str_starts_with(strtolower($url), 'mailto:')) {
                    $url = substr($url, 7);
                }

                return $text === '' || html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8') === $url ? $url : "{$text} ({$url})";
            },
            $html
        );

        // Quebras: <br> é linha; blocos viram parágrafo; célula de tabela separa com espaços.
        $html = (string) preg_replace('#<br\s*/?>#i', "\n", $html);
        $html = (string) preg_replace('#<li\b[^>]*>#i', "\n- ", $html);
        $html = (string) preg_replace('#<hr\b[^>]*>#i', "\n\n----------\n\n", $html);
        $html = (string) preg_replace('#</(p|div|h[1-6]|table|ul|ol|blockquote|section|article|header|footer)\s*>#i', "\n\n", $html);
        $html = (string) preg_replace('#</tr\s*>#i', "\n", $html);
        $html = (string) preg_replace('#</t[dh]\s*>#i', '   ', $html);

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);

        // Espaços dentro da linha, linhas aparadas e no máximo uma linha em branco seguida.
        $lines = array_map(static fn (string $line) => trim((string) preg_replace('/[ \t]+/', ' ', $line)), explode("\n", $text));
        $text  = (string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines));

        return trim($text);
    }
}
