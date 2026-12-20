<?php

namespace App\Support;

use App\Services\EventJoinPaymentService;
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
        // A signed copy must not turn a location rate or a booking deadline into a universal rule.
        if ($document !== 'customer') return [];
        $values = BookingPolicies::published();
        return [
            'noshow_policy' => $values['noshow_policy'],
            'trial_cancel_policy' => $values['trial_cancel_policy'],
            'event_hours' => EventJoinPaymentService::CREDIT_HOURS,
        ];
    }

    // Project legacy bilingual records without modifying the signed snapshot.
    public static function englishSections(array $sections): array
    {
        return array_map(fn($s) => ['title'=>$s['title'], 'en'=>$s['en']], $sections);
    }

    public static function summary(string $summary): string
    {
        // Never guess a translation for an older mixed-language change note.
        return preg_match('/\p{Arabic}/u', $summary) ? 'Review the full terms for this update.' : $summary;
    }

    public static function resolve(array $sections, array $rules, string $document, ?array $template = null): array
    {
        $result = [];
        foreach (($template ?? self::seed($document)) as $key => $section) {
            $text = trim($sections[$key]['en'] ?? '');
            $words = preg_replace('/\[\[\w+\]\]/', '', $text);
            preg_match_all('/\[\[(\w+)\]\]/', $section['en'], $matches);
            foreach ($matches[1] as $variable) {
                $tag = "[[$variable]]";
                if (substr_count($text, $tag) !== 1) {
                    throw ValidationException::withMessages([$key => "Include $tag once."]);
                }
                $text = str_replace($tag, (string) $rules[$variable], $text);
            }
            if (str_contains($text, '[[') || str_contains($text, ']]') ||
                !preg_match('/[a-z]/i', $words) || preg_match('/\p{Arabic}/u', $text)) {
                throw ValidationException::withMessages([$key => 'Review the English text in '.$section['title'].'.']);
            }
            $result[$key] = ['title'=>$section['title'], 'en'=>trim($text)];
        }
        return $result;
    }
}
