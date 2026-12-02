<?php

namespace App\Support;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class BusinessBankDetails
{
    public const IBAN_COUNTRIES = 'AD AE AL AT AZ BA BE BG BH BR BY CH CR CY CZ DE DK DO EE EG ES FI FO FR GB GE GI GL GR GT HR HU IE IL IQ IS IT JO KW KZ LB LC LI LT LU LV MC MD ME MK MR MT MU NL NO PK PL PS PT QA RO RS SA SC SE SI SK SM ST SV TL TN TR UA VA VG XK';

    public static function mode(string $country): string
    {
        return in_array($country, explode(' ', self::IBAN_COUNTRIES), true) ? 'iban' : ($country === 'US' ? 'us' : ($country === 'AU' ? 'au' : 'local'));
    }

    public static function validate(array $input): array
    {
        // Validate types before normalizing; malformed JSON must be a field
        // error, never a TypeError that interrupts an owner's bank update.
        Validator::make($input, [
            'country' => 'required|string', 'iban' => 'nullable|string', 'swift' => 'nullable|string',
        ])->validate();
        $input['country'] = strtoupper(trim($input['country'] ?? ''));
        $input['iban'] = strtoupper(preg_replace('/\s+/', '', $input['iban'] ?? ''));
        $input['swift'] = strtoupper(trim($input['swift'] ?? ''));
        $mode = self::mode($input['country']);
        $data = Validator::make($input, [
            'country' => ['required', 'string', 'size:2', Rule::exists('countries', 'iso2')],
            'bank_name' => 'required|string|max:150', 'holder' => 'required|string|max:150',
            'iban' => ($mode === 'iban' ? 'required' : 'nullable').'|string|max:34',
            'account' => ($mode !== 'iban' ? 'required' : 'nullable').'|string|max:40|regex:/^[a-zA-Z0-9 -]+$/',
            'routing' => (in_array($mode, ['us', 'au'], true) ? 'required' : 'nullable').'|string|max:30',
            'swift' => 'nullable|string|regex:/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/',
        ])->validate();
        if ($mode === 'iban') {
            $iban = $data['iban'];
            $valid = preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/D', $iban) && str_starts_with($iban, $data['country']);
            $remainder = 0;
            if ($valid) {
                foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $char) {
                    foreach (str_split(ctype_alpha($char) ? (string) (ord($char) - 55) : $char) as $digit) {
                        $remainder = ($remainder * 10 + (int) $digit) % 97;
                    }
                }
            }
            if (! $valid || $remainder !== 1) {
                throw ValidationException::withMessages(['bank.iban' => 'Enter a valid IBAN for the selected bank country.']);
            }
        }
        if ($mode === 'us' && ($data['routing'] === '000000000' || ! preg_match('/^\d{9}$/D', $data['routing']) ||
            (3 * ((int) $data['routing'][0] + (int) $data['routing'][3] + (int) $data['routing'][6]) + 7 * ((int) $data['routing'][1] + (int) $data['routing'][4] + (int) $data['routing'][7]) + (int) $data['routing'][2] + (int) $data['routing'][5] + (int) $data['routing'][8]) % 10 !== 0)) {
            throw ValidationException::withMessages(['bank.routing' => 'Enter a valid 9-digit US routing number.']);
        }
        if ($mode === 'au' && ! preg_match('/^\d{3}-?\d{3}$/D', $data['routing'])) {
            throw ValidationException::withMessages(['bank.routing' => 'Enter a six-digit Australian BSB.']);
        }
        if ($mode === 'au') {
            $data['routing'] = str_replace('-', '', $data['routing']);
        }
        // Store only the fields relevant to the selected country.
        if ($mode === 'iban') {
            unset($data['account'],$data['routing']);
        } else {
            unset($data['iban']);
        }

        return $data;
    }
}
