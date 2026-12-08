<?php
/**
 * NetSapiens Web Responder XML builders (Response, Say, Gather, Play,
 * Wait, Hangup, Forward). All text is XML-escaped.
 */
declare(strict_types=1);

namespace App;

final class Xml
{
    /** Wrap verbs in a <Response> document and send it. */
    public static function send(string $inner, bool $asResponse = true): string
    {
        $xml = $asResponse ? "<Response>\n" . $inner . "\n</Response>" : $inner;
        if (!headers_sent()) {
            header('Content-Type: text/xml; charset=utf-8');
        }
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n" . $xml . "\n";
    }

    public static function say(string $text, array $attrs = []): string
    {
        return sprintf(
            '<Say%s>%s</Say>',
            self::attrs($attrs),
            self::esc($text)
        );
    }

    /**
     * @param array $attrs input, numDigits, action, timeout, digitEndTimeout,
     *                     hints, language, smartFormat, numerals
     */
    public static function gather(array $attrs, string $inner = ''): string
    {
        $a = self::attrs($attrs);
        if ($inner === '') {
            return "<Gather{$a}></Gather>";
        }
        return "<Gather{$a}>\n" . $inner . "\n</Gather>";
    }

    public static function play(string $url, ?string $action = null): string
    {
        $attrs = $action !== null ? self::attrs(['action' => $action]) : '';
        return sprintf('<Play%s>%s</Play>', $attrs, self::esc($url));
    }

    public static function wait(int $seconds = 1): string
    {
        return '<Wait timeout="' . max(0, $seconds) . '"></Wait>';
    }

    public static function hangup(): string
    {
        return '<Hangup/>';
    }

    public static function forward(string $destination, bool $byCaller = false): string
    {
        $attrs = $byCaller ? " ByCaller='yes'" : '';
        return sprintf('<Forward%s>%s</Forward>', $attrs, self::esc(trim($destination)));
    }

    private static function attrs(array $attrs): string
    {
        $out = '';
        foreach ($attrs as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $out .= sprintf(' %s="%s"', $name, self::esc((string)$value));
        }
        return $out;
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
