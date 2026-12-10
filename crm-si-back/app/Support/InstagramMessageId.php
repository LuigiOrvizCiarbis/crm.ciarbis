<?php

namespace App\Support;

/**
 * Alias de mids de Instagram. Un mid de Meta es base64 de
 * `PREFIJO:1:IGMessageID:<cuentaIG>:<hilo>:<mensaje>` con los escapes
 * Z→ZA, /→ZB, +→ZC, =→ZD. En algunas cuentas Meta entrega el mismo mensaje con
 * prefijos distintos según la vía (Send API devuelve `ig_dm_item`, el echo del
 * webhook llega con `new_ig_dm_item`). Es comportamiento observado en prod, no
 * documentado por Meta.
 */
final class InstagramMessageId
{
    private const PREFIXES = ['ig_dm_item', 'new_ig_dm_item'];

    private const UNESCAPE = ['A' => 'Z', 'B' => '/', 'C' => '+', 'D' => '='];

    /**
     * @return list<string> el mid primero y luego los mids equivalentes con los otros prefijos conocidos
     */
    public static function aliases(string $mid): array
    {
        $unescaped = preg_replace_callback('/Z([ABCD])/', fn (array $m) => self::UNESCAPE[$m[1]], $mid);
        $decoded = base64_decode($unescaped, true);

        if ($decoded === false
            || ! preg_match('/\A(new_ig_dm_item|ig_dm_item):1:IGMessageID:\d+:\d+:\d+\z/', $decoded, $match)
            || self::encode($decoded) !== $mid) {
            return [$mid];
        }

        $rest = substr($decoded, strlen($match[1]));
        $aliases = [$mid];
        foreach (self::PREFIXES as $prefix) {
            if ($prefix !== $match[1]) {
                $aliases[] = self::encode($prefix.$rest);
            }
        }

        return $aliases;
    }

    private static function encode(string $value): string
    {
        return strtr(base64_encode($value), ['Z' => 'ZA', '/' => 'ZB', '+' => 'ZC', '=' => 'ZD']);
    }
}
