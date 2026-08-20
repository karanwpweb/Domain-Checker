<?php

namespace App\Services\Normalization;

/**
 * Curated multi-label public suffixes, deliberately NOT the full Mozilla/ICANN PSL.
 *
 * The full list requires either bundling a ~9,000-line data file or fetching it live
 * from publicsuffix.org — both conflict with the normalizer being a pure, offline,
 * zero-I/O function (PLAN.md §7/§3a). This curated set covers the ccTLD patterns that
 * actually show up in backlink-candidate lists (uk/au/nz/za/in/jp/kr/br/mx/sg/hk/id/cn
 * and a handful of others). Extend this array if a real batch surfaces a suffix it
 * misses — that's a five-minute fix, not a redesign.
 */
final class PublicSuffixList
{
    /** @var array<string, true> */
    private const TWO_LABEL_SUFFIXES = [
        'co.uk' => true, 'org.uk' => true, 'me.uk' => true, 'ltd.uk' => true,
        'plc.uk' => true, 'net.uk' => true, 'sch.uk' => true, 'ac.uk' => true,
        'gov.uk' => true, 'nhs.uk' => true, 'police.uk' => true,
        'com.au' => true, 'net.au' => true, 'org.au' => true, 'edu.au' => true,
        'gov.au' => true, 'id.au' => true, 'asn.au' => true,
        'co.nz' => true, 'net.nz' => true, 'org.nz' => true, 'govt.nz' => true,
        'ac.nz' => true, 'school.nz' => true,
        'co.za' => true, 'org.za' => true, 'net.za' => true, 'gov.za' => true,
        'web.za' => true, 'ac.za' => true,
        'co.in' => true, 'net.in' => true, 'org.in' => true, 'gov.in' => true,
        'ac.in' => true, 'firm.in' => true, 'gen.in' => true, 'ind.in' => true,
        'co.jp' => true, 'or.jp' => true, 'ne.jp' => true, 'ac.jp' => true,
        'go.jp' => true, 'ad.jp' => true,
        'co.kr' => true, 'or.kr' => true, 'ne.kr' => true, 'go.kr' => true,
        'com.br' => true, 'net.br' => true, 'org.br' => true, 'gov.br' => true,
        'com.mx' => true, 'net.mx' => true, 'org.mx' => true, 'gob.mx' => true,
        'com.sg' => true, 'net.sg' => true, 'org.sg' => true, 'gov.sg' => true,
        'com.hk' => true, 'net.hk' => true, 'org.hk' => true, 'gov.hk' => true,
        'co.id' => true, 'net.id' => true, 'org.id' => true, 'go.id' => true,
        'com.cn' => true, 'net.cn' => true, 'org.cn' => true, 'gov.cn' => true,
        'com.tr' => true, 'net.tr' => true, 'org.tr' => true, 'gov.tr' => true,
        'com.tw' => true, 'net.tw' => true, 'org.tw' => true, 'gov.tw' => true,
        'co.il' => true, 'net.il' => true, 'org.il' => true, 'gov.il' => true,
        'com.ar' => true, 'net.ar' => true, 'org.ar' => true, 'gob.ar' => true,
        'co.th' => true, 'net.th' => true, 'org.th' => true, 'go.th' => true,
        'com.ph' => true, 'net.ph' => true, 'org.ph' => true, 'gov.ph' => true,
        'com.vn' => true, 'net.vn' => true, 'org.vn' => true, 'gov.vn' => true,
        'co.ke' => true, 'or.ke' => true, 'go.ke' => true,
        'com.ng' => true, 'net.ng' => true, 'org.ng' => true, 'gov.ng' => true,
        'com.pk' => true, 'net.pk' => true, 'org.pk' => true, 'gov.pk' => true,
        'com.bd' => true, 'net.bd' => true, 'org.bd' => true, 'gov.bd' => true,
        'co.ug' => true, 'or.ug' => true, 'go.ug' => true,
        'gov.io' => true,
    ];

    /**
     * Returns how many trailing labels make up the public suffix for this domain.
     * 1 for an ordinary TLD ("example.com" -> "com"), 2 for a known two-label
     * suffix ("example.co.uk" -> "co.uk").
     *
     * @param  string[]  $labels  domain split on '.', lowercase, already IDN-normalized
     */
    public function suffixLength(array $labels): int
    {
        $count = count($labels);

        if ($count >= 3) {
            $lastTwo = $labels[$count - 2].'.'.$labels[$count - 1];
            if (isset(self::TWO_LABEL_SUFFIXES[$lastTwo])) {
                return 2;
            }
        }

        return 1;
    }
}
