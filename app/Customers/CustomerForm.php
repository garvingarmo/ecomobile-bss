<?php

namespace App\Customers;

use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The customer fields, checked as Settings → Activation asks (owner, Dec 4 2026: changeable at any time). Used by the
 * staff pages now and by the portal API later.
 */
final class CustomerForm
{
    public const STATES = ['AL', 'AK', 'AZ', 'AR', 'CA', 'CO', 'CT', 'DE', 'DC', 'FL', 'GA', 'HI', 'ID', 'IL', 'IN', 'IA', 'KS', 'KY', 'LA',
        'ME', 'MD', 'MA', 'MI', 'MN', 'MS', 'MO', 'MT', 'NE', 'NV', 'NH', 'NJ', 'NM', 'NY', 'NC', 'ND', 'OH', 'OK', 'OR', 'PA', 'PR', 'RI',
        'SC', 'SD', 'TN', 'TX', 'UT', 'VT', 'VA', 'WA', 'WV', 'WI', 'WY'];

    /** required, optional or off */
    public static function ask(string $field): string
    {
        return (string) Settings::get("activation.{$field}");
    }

    public static function customerChoosesPin(): bool
    {
        return Settings::get('activation.pin') === 'customer';
    }

    /**
     * Checked and cleaned customer fields. $creating: a new account (the PIN may be asked).
     *
     * @return array<string, string|null>
     *
     * @throws ValidationException
     */
    /** API orders (dealer portal): phone and email optional, whatever Settings → Activation asks of staff. */
    public static bool $contactOptional = false;

    public static function validate(array $input, bool $creating): array
    {
        $digits = fn ($v) => $v === null ? null : preg_replace('/\D/', '', (string) $v);
        $trim = fn ($v) => $v === null ? null : (trim((string) $v) === '' ? null : trim(preg_replace('/\s+/', ' ', (string) $v)));
        $phone = $digits($input['phone'] ?? null);
        if ($phone !== null && strlen($phone) === 11 && $phone[0] === '1') {
            $phone = substr($phone, 1);
        }
        $data = [
            'first_name' => $trim($input['first_name'] ?? null), 'last_name' => $trim($input['last_name'] ?? null),
            'phone' => $phone ?: null, 'email' => $trim($input['email'] ?? null) ? strtolower($trim($input['email'])) : null,
            'address1' => $trim($input['address1'] ?? null), 'address2' => $trim($input['address2'] ?? null),
            'city' => $trim($input['city'] ?? null), 'state' => $trim($input['state'] ?? null) ? strtoupper($trim($input['state'])) : null,
            'zip' => $digits($input['zip'] ?? null) ?: null, 'pin' => $digits($input['pin'] ?? null) ?: null,
        ];

        $need = fn (string $setting) => self::ask($setting) === 'required' && ! (self::$contactOptional && in_array($setting, ['phone', 'email'], true)) ? 'required' : 'nullable';
        $name = ['required', 'string', 'max:60', 'regex:/^[\pL\pM\' .-]+$/u'];
        $pinLength = (int) Settings::get('activation.pin_length');
        $rules = [
            'first_name' => $name, 'last_name' => $name,
            'phone' => [$need('phone'), 'regex:/^[2-9]\d{9}$/'],
            'email' => [$need('email'), 'email:rfc', 'max:150'],
            'address1' => [$need('address'), 'string', 'max:100'],
            'address2' => ['nullable', 'string', 'max:100'],
            'city' => [$need('address'), 'string', 'max:60'],
            'state' => [$need('address'), Rule::in(self::STATES)],
            'zip' => [$need('address'), 'regex:/^\d{5}$/'],
            'pin' => $creating && self::customerChoosesPin()
                ? ['required', "regex:/^\\d{{$pinLength}}$/", fn ($a, $v, $fail) => self::weak($v) ? $fail('Choose a PIN that is not one digit repeated or a simple run like 1234.') : null]
                : ['prohibited'],
        ];
        // A field that is not asked is not kept.
        foreach (['phone' => ['phone'], 'email' => ['email'], 'address' => ['address1', 'address2', 'city', 'state', 'zip']] as $setting => $fields) {
            if (self::ask($setting) === 'off') {
                foreach ($fields as $f) {
                    $data[$f] = null;
                    $rules[$f] = ['nullable'];
                }
            }
        }
        if (! ($creating && self::customerChoosesPin())) {
            $data['pin'] = null;
        }

        Validator::make($data, $rules, [
            'phone.regex' => 'Enter a 10-digit US phone number.', 'zip.regex' => 'Enter a 5-digit ZIP code.',
            'state.in' => 'Choose a US state.', 'pin.regex' => "Enter a {$pinLength}-digit PIN.",
            'first_name.regex' => 'Use letters only.', 'last_name.regex' => 'Use letters only.',
        ])->validate();

        return $data;
    }

    /** What USPS said about the last address (shown after saving), or null. */
    public static ?string $uspsNote = null;

    public static function fromRequest(Request $request, bool $creating): array
    {
        $data = self::validate($request->only(['first_name', 'last_name', 'phone', 'email', 'address1', 'address2', 'city', 'state', 'zip', 'pin']), $creating);

        return self::usps($data, $request->boolean('address_as_entered'));
    }

    /**
     * Puts the service address in USPS form (owner, Dec 8 2026: Wi-Fi Calling needs a USPS-known 911 address). Unknown
     * to USPS: refused unless staff tick "Use the address as entered". USPS not set up or not answering: kept as typed.
     */
    public static function usps(array $data, bool $asEntered, array $map = ['address1' => 'address1', 'address2' => 'address2', 'city' => 'city', 'state' => 'state', 'zip' => 'zip']): array
    {
        self::$uspsNote = null;
        if (empty($data[$map['address1']])) {
            return $data;
        }
        $r = \App\Addresses\Usps::check(['address1' => $data[$map['address1']], 'address2' => $data[$map['address2']] ?? null,
            'city' => $data[$map['city']] ?? null, 'state' => $data[$map['state']] ?? null, 'zip' => $data[$map['zip']] ?? null]);
        if ($r['status'] === 'not_found') {
            if (! $asEntered) {
                throw ValidationException::withMessages([$map['address1'] => $r['message'].' Or tick "Use the address as entered".']);
            }
            self::$uspsNote = 'Address kept as entered (USPS does not know it).';

            return $data;
        }
        if ($r['status'] === 'ok') {
            foreach (['address1', 'address2', 'city', 'state', 'zip'] as $f) {
                $data[$map[$f]] = $r['address'][$f] !== '' ? $r['address'][$f] : null;
            }
            self::$uspsNote = trim(($r['changed'] ? 'Address put in USPS form.' : '').' '.$r['note']) ?: null;
        }

        return $data;
    }

    /** A new PIN: random digits, never weak. */
    public static function generatePin(): string
    {
        $n = (int) Settings::get('activation.pin_length');
        do {
            $pin = str_pad((string) random_int(0, 10 ** $n - 1), $n, '0', STR_PAD_LEFT);
        } while (self::weak($pin));

        return $pin;
    }

    public static function weak(string $pin): bool
    {
        return count(array_unique(str_split($pin))) === 1 || str_contains('01234567890', $pin) || str_contains('09876543210', $pin);
    }
}
