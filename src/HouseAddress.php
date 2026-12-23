<?php

namespace Hooey\Residences;

/**
 * Tolerant house-address parsing for house-number login.
 * Accepts e.g. x栋x单元xxxx / x栋3单元xxxx / x-3-xxxx, with an
 * optional community-name prefix. Building and unit are required:
 * a bare room number matches many houses and is never accepted.
 */
class HouseAddress
{
    private const CN = [
        '一' => 1, '二' => 2, '两' => 2, '三' => 3, '四' => 4, '五' => 5,
        '六' => 6, '七' => 7, '八' => 8, '九' => 9, '十' => 10,
    ];

    /** @return array{building:string,unit:string,room_no:string}|null */
    public static function parse(string $input): ?array
    {
        $s = preg_replace('/\s+/u', '', trim($input));
        $s = str_replace(['号房', '房号'], '', $s);
        // Drop an optional community-name prefix before the building no.
        $s = preg_replace('/^[^\d]+(?=\d)/u', '', $s);
        $s = rtrim($s, '号室');

        if (preg_match('/^(\d{1,3})栋?([一二两三四五六七八九十\d]{1,3})单元(\d{3,5})$/u', $s, $m)
            || preg_match('/^(\d{1,3})[-_\/](\d{1,2})[-_\/](\d{3,5})$/', $s, $m)) {
            $unitNum = ctype_digit($m[2]) ? (int) $m[2] : (self::CN[$m[2]] ?? null);
            if ($unitNum === null || $unitNum < 1 || $unitNum > 30) {
                return null;
            }
            $cn = array_search($unitNum, self::CN, true);
            if ($cn === false) {
                return null;
            }

            return [
                'building' => ((int) $m[1]).'栋',
                'unit' => $cn.'单元',
                'room_no' => $m[3],
            ];
        }

        return null;
    }
}
