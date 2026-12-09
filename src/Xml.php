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
        // Keep no prompt <Say> outside its <Gather>: anything spoken right
        // before a gather moves inside it, so input is collected while the
        // prompt is still being spoken (and digits pressed during it are
        // not lost). Transition Says (with an action) never move.
        if (Config::get('ivr.say_inside_gather', true)) {
            $inner = preg_replace_callback(
                '#((?:<Say\b(?![^>]*\baction=)[^>]*>.*?</Say>\s*)+)(<Gather\b[^>]*>)#s',
                static fn (array $m): string => $m[2] . "\n" . rtrim($m[1]),
                $inner
            ) ?? $inner;
        }
        // NetSapiens plays only the first <Say> of a prompt group (only
        // one nested <Say> per <Gather>, some builds only one per XML):
        // merge every run of consecutive Says into a single Say so the
        // whole prompt is heard. Transition Says (with an action) keep
        // their own element.
        $inner = preg_replace_callback(
            '#(?:<Say\b(?![^>]*\baction=)[^>]*>.*?</Say>\s*)+#s',
            static function (array $m): string {
                if (!preg_match_all('#<Say\b[^>]*>.*?</Say>#s', $m[0], $mm)) {
                    return $m[0];
                }
                $open = '';
                $texts = [];
                foreach ($mm[0] as $one) {
                    if ($open === '' && preg_match('#^<Say\b[^>]*>#', $one, $o)) {
                        $open = $o[0];
                    }
                    if (preg_match('#^<Say\b[^>]*>(.*)</Say>$#s', $one, $t)) {
                        $body = trim($t[1]);
                        if ($body !== '') {
                            $texts[] = $body;
                        }
                    }
                }
                preg_match('/(\s*)$/', $m[0], $trail);
                return $open . implode(' ', $texts) . '</Say>' . ($trail[1] ?? '');
            },
            $inner
        ) ?? $inner;
        $xml = $asResponse ? "<Response>" . $inner . "\n</Response>" : $inner;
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
