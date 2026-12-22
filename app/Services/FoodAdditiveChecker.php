<?php

namespace App\Services;

class FoodAdditiveChecker
{
    private const VEGAN_SOCIETY_SOURCE = 'https://www.vegansociety.com/news/blog/how-avoid-buying-non-vegan-products';

    private const GELATINE_SOURCE = 'https://www.vegansociety.com/sites/default/files/uploads/downloads/Vegan_Guide_for_Childcare_Providers.pdf';

    private const EFSA_SOURCE = 'https://www.efsa.europa.eu/en/topics/topic/food-additives';

    private const SOURCE_DEPENDENT_PREFERENCES = [
        'vegan', 'vegetarian', 'pescatarian', 'halal', 'no_pork', 'no_beef',
        'gluten_free', 'dairy_free', 'lactose_free',
    ];

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $dietaryPreferences
     */
    public function check(array &$data, array $dietaryPreferences): void
    {
        $catalogue = json_decode(file_get_contents(resource_path('food-additives.json')), true, 512, JSON_THROW_ON_ERROR);
        $entries = $catalogue['entries'];
        $names = [];

        foreach ($entries as $code => $name) {
            foreach (explode(';', $name) as $alias) {
                $alias = mb_strtolower(trim($alias));
                if ($alias !== '' && ! isset($names[$alias])) {
                    $names[$alias] = $code;
                }
            }
        }

        $names['carmine'] = 'E120';
        $names['cochineal extract'] = 'E120';
        $names['gelatin'] = 'E441';
        $found = [];
        $labelTexts = array_merge(array_column($data['ingredients'], 'original_name'), $data['additives']);

        foreach ($labelTexts as $labelText) {
            preg_match_all('/(?<![a-z0-9])(?:e\s*[- ]?\s*|ins\s*[- ]?\s*)(\d{3,4})([a-z])?(?:\s*\(\s*([ivx]+)\s*\))?(?![a-z0-9])/iu', $labelText, $matches, PREG_SET_ORDER);
            preg_match_all('/\b(?:colou?r(?:ing)?|emulsifier|preservative|stabili[sz]er|additive)\s*[:(]\s*(\d{3,4})([a-z])?(?![a-z0-9])/iu', $labelText, $numberedAdditives, PREG_SET_ORDER);

            foreach (array_merge($matches, $numberedAdditives) as $match) {
                $code = 'E'.$match[1].strtoupper($match[2] ?? '');
                if (! empty($match[3])) {
                    $code .= '('.strtoupper($match[3]).')';
                }
                $found[$code][] = $labelText;
            }

            $name = mb_strtolower(trim($labelText, " \t\n\r\0\x0B.,;:"));
            if (isset($names[$name])) {
                $found[$names[$name]][] = $labelText;
            }
        }

        $data['e_number_details'] = [];

        foreach ($found as $code => $evidence) {
            $evidence = array_values(array_unique($evidence));
            $assessments = [];

            foreach (array_intersect($dietaryPreferences, self::SOURCE_DEPENDENT_PREFERENCES) as $preference) {
                $assessment = $this->assess($code, $preference);
                $assessments[$preference] = $assessment['status'];
                $this->mergeConcern($data['health_concerns'], $preference, $assessment, $evidence);
            }

            $data['e_number_details'][] = [
                'e_number' => $code,
                'name' => $entries[$code] ?? null,
                'recognized' => isset($entries[$code]),
                'evidence' => $evidence,
                'dietary_assessments' => (object) $assessments,
                'source_url' => match ($code) {
                    'E441' => self::GELATINE_SOURCE,
                    'E542' => self::VEGAN_SOCIETY_SOURCE,
                    default => isset($entries[$code]) ? $catalogue['source'] : null,
                },
                'dietary_source_url' => match ($code) {
                    'E120' => self::EFSA_SOURCE,
                    'E441' => self::GELATINE_SOURCE,
                    'E542', 'E901', 'E904' => self::VEGAN_SOCIETY_SOURCE,
                    default => null,
                },
            ];
        }
    }

    /** @return array{status: string, message_my: string} */
    private function assess(string $code, string $preference): array
    {
        if (in_array($preference, ['vegan', 'vegetarian'], true) && in_array($code, ['E120', 'E904'], true)) {
            return [
                'status' => 'needs_review',
                'message_my' => $code.' သည် အင်းဆက်မှရရှိသောကြောင့် vegan နှင့် vegetarian အစားအသောက်များအတွက် မသင့်တော်ပါ။',
            ];
        }

        if ($preference === 'vegan' && $code === 'E901') {
            return [
                'status' => 'needs_review',
                'message_my' => 'E901 သည် ပျားဖယောင်းဖြစ်သောကြောင့် vegan အစားအသောက်အတွက် မသင့်တော်ပါ။',
            ];
        }

        if (in_array($preference, ['vegan', 'vegetarian'], true) && in_array($code, ['E441', 'E542'], true)) {
            return [
                'status' => 'needs_review',
                'message_my' => $code.' သည် တိရစ္ဆာန်မှရရှိသောကြောင့် vegan နှင့် vegetarian အစားအသောက်များအတွက် မသင့်တော်ပါ။',
            ];
        }

        return [
            'status' => 'unable_to_assess',
            'message_my' => $code.' ၏ မူရင်းနှင့် ရွေးထားသော အစားအသောက်အတွက် သင့်တော်မှုကို အတည်မပြုနိုင်ပါ။ ထုတ်လုပ်သူ သို့မဟုတ် သက်ဆိုင်ရာ အသိအမှတ်ပြုလက်မှတ်ကို စစ်ဆေးပါ။',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $concerns
     * @param  array{status: string, message_my: string}  $assessment
     * @param  array<int, string>  $evidence
     */
    private function mergeConcern(array &$concerns, string $preference, array $assessment, array $evidence): void
    {
        foreach ($concerns as &$concern) {
            if ($concern['preference_key'] !== $preference) {
                continue;
            }

            if ($concern['status'] === 'no_conflict_detected') {
                $concern['message_my'] = '';
            }
            if ($assessment['status'] === 'needs_review' || $concern['status'] === 'no_conflict_detected') {
                $concern['status'] = $assessment['status'];
            }
            $concern['evidence'] = array_values(array_unique(array_merge($concern['evidence'], $evidence)));
            $concern['message_my'] = trim($concern['message_my'].' '.$assessment['message_my']);

            return;
        }

        $concerns[] = [
            'preference_key' => $preference,
            'status' => $assessment['status'],
            'evidence' => $evidence,
            'message_my' => $assessment['message_my'],
        ];
    }
}
