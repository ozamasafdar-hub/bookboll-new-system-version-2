<?php

namespace App\Support;

use App\Services\{BookingWalletService, EventJoinPaymentService};
use Illuminate\Validation\ValidationException;

final class PlatformPolicies
{
    public static function seed(string $document): array
    {
        $all = json_decode(file_get_contents(resource_path('policy-sections.json')), true, 512, JSON_THROW_ON_ERROR);
        abort_unless(isset($all[$document]), 404);
        return $all[$document];
    }

    public static function rules(string $document): array
    {
        if ($document === 'privacy') return [];
        $rates = app(MarketSettings::class);
        if ($document === 'provider') {
            return [
                'facility' => $rates->rate('facility'),
                'program' => $rates->rate('program'),
                'site' => $rates->websiteRate(),
                'hold_days' => BookingWalletService::DEFAULT_HOLD_DAYS,
            ];
        }
        $values = BookingPolicies::published();
        $minutes = $values['deposit_payment_timeout_minutes'];
        $hours = $values['cancellation_hours'];
        return [
            'booking_hold_minutes' => $values['booking_hold_minutes'],
            'deadline' => [
                'en' => $minutes > 0 ? "Complete online payment within $minutes minutes of booking. Unpaid reservations can expire after that." : '',
                'ar' => $minutes > 0 ? "أكمل الدفع الإلكتروني خلال $minutes دقيقة من الحجز. قد ينتهي الحجز بعد ذلك." : '',
            ],
            'cancellation' => [
                'en' => $hours ? "Cancel at least $hours hours before the scheduled start for an automatic refund of eligible online payments. Later cancellations receive no refund." : 'Cancel by the scheduled start for an automatic refund of eligible online payments. Later cancellations receive no refund.',
                'ar' => $hours ? "ألغِ قبل الموعد بما لا يقل عن $hours ساعة لاسترداد المدفوعات المؤهلة تلقائيًا. لا استرداد بعد ذلك." : 'ألغِ بحلول موعد البدء لاسترداد المدفوعات المؤهلة تلقائيًا. لا استرداد بعد ذلك.',
            ],
            'noshow_policy' => $values['noshow_policy'],
            'trial_cancel_policy' => $values['trial_cancel_policy'],
            'event' => $rates->rate('event'),
            'event_hours' => EventJoinPaymentService::CREDIT_HOURS,
        ];
    }

    public static function resolve(array $sections, array $rules, string $document): array
    {
        $seed = self::seed($document);
        $result = [];
        foreach ($seed as $key => $section) {
            $result[$key] = array_intersect_key($section, array_flip(['title','title_ar']));
            foreach (['en','ar'] as $lang) {
                $text = trim($sections[$key][$lang] ?? '');
                preg_match_all('/\[\[(\w+)\]\]/', $section['en'], $matches);
                foreach ($matches[1] as $variable) {
                    $tag = "[[$variable]]";
                    if (substr_count($text, $tag) !== 1) {
                        throw ValidationException::withMessages([$key => "Include $tag once in both languages."]);
                    }
                    $value = $rules[$variable];
                    $text = str_replace($tag, is_array($value) ? $value[$lang] : (string) $value, $text);
                }
                if (str_contains($text, '[[') || str_contains($text, ']]') ||
                    !preg_match($lang === 'en' ? '/[a-z]/i' : '/\p{Arabic}/u', $sections[$key][$lang] ?? '')) {
                    throw ValidationException::withMessages([$key => "Review both languages in ".$section['title'].'.']);
                }
                $result[$key][$lang] = trim($text);
            }
        }
        return $result;
    }
}
