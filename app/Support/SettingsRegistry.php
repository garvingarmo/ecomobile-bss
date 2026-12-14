<?php

namespace App\Support;

/**
 * Every back-office setting: group, label, type, default, limits and help text. A setting not listed here does not
 * exist. Groups appear as pages under Settings on the staff site.
 */
final class SettingsRegistry
{
    public const GROUPS = [
        'security' => 'Security',
        'plans' => 'Plans and lifecycle',
        'activation' => 'Activation',
        'carriers' => 'Carriers',
        'notices' => 'Customer notifications',
    ];

    /** key => [group, label, type (int|bool|choice|money: cents, entered in dollars), default, min, max, help, choices (for choice)] */
    public const ALL = [
        'security.trusted_device_days' => ['security', 'Remember a computer for (days)', 'int', 90, 0, 365,
            'After a correct two-factor code, a computer can skip the code for this many days (the password is still needed). 0 switches "Remember this computer" off. Lowering it does not shorten computers already remembered: use "Forget" for that.'],
        'security.login_max_attempts' => ['security', 'Wrong sign-in attempts before slowing down', 'int', 5, 3, 20,
            'Per email and IP address, within a minute. The same limit applies to wrong two-factor codes.'],
        'security.code_step_minutes' => ['security', 'Minutes to enter the code after the password', 'int', 10, 2, 30,
            'After the password, the code (or the two-factor set-up) must be done within this time.'],
        'security.password_min_length' => ['security', 'Minimum password length', 'int', 12, 10, 64,
            'For new passwords. Upper- and lower-case letters and a number are always required.'],
        // The authenticator code on actions (cancel a line, change a balance, Telgoo5 top-ups), per role (owner, Dec 14
        // 2026: a switch for testing). Sign-in and API / integration keys always ask. A person can have their own choice.
        'security.action_code.admin' => ['security', 'Ask Admins for the authenticator code on actions', 'bool', true, null, null,
            'Off: Admins cancel lines, change balances and give top-ups without the code (testing). Sign-in and Integrations keys still ask.'],
        'security.action_code.csr_manager' => ['security', 'Ask CSR Managers for the authenticator code on actions', 'bool', true, null, null,
            'Off: CSR Managers cancel lines, change balances and give top-ups without the code (testing).'],
        'security.action_code.csr' => ['security', 'Ask CSRs for the authenticator code on actions', 'bool', true, null, null,
            'For actions a CSR can do that ask for the code.'],
        'security.action_code.inventory' => ['security', 'Ask Inventory staff for the authenticator code on actions', 'bool', true, null, null,
            'For actions Inventory staff can do that ask for the code.'],
        'security.disable_unused_days' => ['security', 'Switch off accounts unused for (days)', 'int', 60, 0, 365,
            'A staff account with no sign-in for this many days is switched off (checked daily; an account never used counts from when it was made). The last active admin is never switched off. 0 turns this off. An admin can switch an account back on.'],

        // Plans and lifecycle: company defaults; a plan can set its own (owner, Dec 3 2026: all settings).
        'plans.tax_display' => ['plans', 'Prices are shown', 'choice', 'added', null, null,
            'Prepaid prices with tax added on top or with tax included. A plan can differ.',
            ['added' => 'Plus tax', 'included' => 'Tax included']],
        // Lifecycle of a prepaid line (owner, Dec 4 2026): plan expires → grace period (line suspended: PWG plan 888,
        // decision 33) → deactivated → reactivation window (same number, fee) → number released.
        'plans.grace_days' => ['plans', 'Grace period after expiry (days)', 'int', 5, 0, 60,
            'After the plan expires unpaid, the line is suspended (prepaid: always) for this many days, waiting for a top-up. Then it is deactivated. A plan can set its own.'],
        'plans.number_retention_days' => ['plans', 'Reactivate within (days after deactivation)', 'int', 30, 0, 365,
            'After deactivation, the customer can still reactivate the same number for this many days. Then the number is released.'],
        'plans.reactivation_fee_cents' => ['plans', 'Reactivation fee ($)', 'money', 0, 0, 100000,
            'Charged when a deactivated line is reactivated within the window. 0 = free.'],
        // Customer notifications (owner, Dec 14 2026; reminders belong here, not in plans and lifecycle: Dec 4 2026)
        'notices.email' => ['notices', 'Send customer emails', 'bool', true, null, null,
            'Receipts and notices by email to customers of accounts the BSS runs (each account\'s own "Transactional email" setting still applies). Off: written to the log, not sent. Customers run by Telgoo5 get Telgoo5\'s.'],
        'notices.reminder_days' => ['notices', 'Renewal reminder (days before expiry)', 'int', 3, 0, 14,
            'This many days before a prepaid plan ends, the customer gets a reminder saying how it will be paid (autopay, balance, or pay now). 0 = no reminders.'],
        'plans.autopay_hours_before' => ['plans', 'Autopay charges the card (hours before expiry)', 'int', 24, 1, 168,
            'Accounts the BSS runs with autopay on: this long before a plan expires, the main card is charged for what the wallet is short of; the line then renews from the wallet at expiry. A declined card is tried again once a day until then.'],
        // Postpaid (owner, Dec 4 2026: two lifecycles): bill due → grace (line works) → suspended → deactivated → reactivate → released.
        'plans.postpaid.tax_display' => ['plans', 'Prices are shown', 'choice', 'added', null, null,
            'Postpaid prices with tax added on top or with tax included. A plan can differ.',
            ['added' => 'Plus tax', 'included' => 'Tax included']],
        'plans.postpaid.grace_days' => ['plans', 'Grace period after the bill is due (days)', 'int', 5, 0, 60,
            'The line keeps working while the bill is unpaid for this many days. Then it is suspended. A plan can set its own.'],
        'plans.postpaid.suspended_days' => ['plans', 'Suspended before deactivation (days)', 'int', 30, 0, 120,
            'The line stays suspended this many days, waiting for payment. Then it is deactivated.'],
        'plans.postpaid.number_retention_days' => ['plans', 'Reactivate within (days after deactivation)', 'int', 30, 0, 365,
            'After deactivation, the customer can still reactivate the same number for this many days. Then the number is released.'],
        'plans.postpaid.reactivation_fee_cents' => ['plans', 'Reactivation fee ($)', 'money', 0, 0, 100000,
            'Charged when a deactivated line is reactivated within the window. 0 = free.'],

        // Activation (owner, Dec 4 2026): what is asked of the customer when a line is activated; changeable any time.
        'activation.phone' => ['activation', 'Contact phone', 'choice', 'optional', null, null,
            'The customer\'s contact phone number (10 digits).', ['required' => 'Required', 'optional' => 'Optional', 'off' => 'Not asked']],
        'activation.email' => ['activation', 'Email', 'choice', 'optional', null, null,
            'The customer\'s email address.', ['required' => 'Required', 'optional' => 'Optional', 'off' => 'Not asked']],
        'activation.address' => ['activation', 'Service address', 'choice', 'required', null, null,
            'Street, city, state and ZIP of the account holder. Sent to the carrier with the activation when the carrier asks for it.', ['required' => 'Required', 'optional' => 'Optional', 'off' => 'Not asked']],
        'activation.pin' => ['activation', 'Account PIN', 'choice', 'generated', null, null,
            'The PIN that protects the account (port-outs, support). Customer chooses: entered at activation. Generated: the BSS makes one; staff can show it to the customer.',
            ['customer' => 'Customer chooses', 'generated' => 'Generated by the BSS']],
        'activation.pin_length' => ['activation', 'PIN length (digits)', 'int', 4, 4, 8,
            'Digits in an account PIN, chosen or generated.'],
        'activation.imei' => ['activation', 'Phone IMEI', 'choice', 'optional', null, null,
            'The phone\'s IMEI (14 to 16 digits) on each line, sent to the carrier with the activation. The dealer portal asks it optional for a T-Mobile physical SIM.',
            ['required' => 'Required', 'optional' => 'Optional', 'off' => 'Not asked']],
        'activation.sim_in_inventory' => ['activation', 'SIM must be in BSS inventory', 'bool', false, null, null,
            'On: a SIM not in the BSS inventory is refused. Off: it is checked with the carrier only (until the carrier\'s SIM files are imported). A SIM that is in inventory must always be free and belong to the chosen carrier.'],
        // The order engine (dealer portal flow, docs/portal-activation-spec.md, Dec 8 2026).
        'activation.noanswer_minutes' => ['activation', 'No answer: keep checking for (minutes)', 'int', 15, 5, 120,
            'When the carrier does not answer an activation, the SIM stays held and is checked every minute for this long. In use at the carrier: activated (staff enter the number). Still free after this time: not activated, the SIM is freed.'],
        'activation.watch_alert_minutes' => ['activation', 'Waiting line: alert after (minutes)', 'int', 60, 10, 1440,
            'A paid line still waiting (top-up not through, or number unknown) is flagged for staff after this long.'],
        'activation.watch_give_up_hours' => ['activation', 'Waiting line: give up after (hours)', 'int', 72, 1, 336,
            'After this long the order stops trying; the line stays as it is at the carrier and is flagged for staff to finish or disconnect.'],
        'activation.send_holder_to_carrier' => ['activation', 'Send the service address as the E911 address', 'bool', true, null, null,
            'On: the service address goes to the carrier as the E911 address (Wi-Fi Calling) with the activation, plan purchases and plan changes, and Wi-Fi Calling is added when the carrier did not. Off: no E911 address is sent.'],

        // Carriers (owner, Dec 4 2026).
        'carriers.activations_when_down' => ['carriers', 'Activations when a carrier is paused or down', 'choice', 'refuse', null, null,
            'Refuse: the activation or port-in is refused at once and the dealer can try again later. Queue: it waits and is sent when the carrier is back. Other requests (suspend, restore, changes) always wait in the queue.',
            ['refuse' => 'Refuse', 'queue' => 'Queue until the carrier is back']],
    ];

    /** @return array<string, string> */
    public static function choices(string $key): array
    {
        return self::ALL[$key][7] ?? [];
    }

    public static function exists(string $key): bool
    {
        return isset(self::ALL[$key]);
    }

    /** @return array<string, array> keys of one group */
    public static function group(string $group): array
    {
        return array_filter(self::ALL, fn ($s) => $s[0] === $group);
    }

    /**
     * Sections within a settings page: title => [description, keys]. A group without sections is one section.
     * 'prepaid' / 'postpaid' marks a section that shows that lifecycle's timeline above its fields.
     */
    public const SECTIONS = [
        'plans' => [
            'Prepaid plans' => ['Prices, and what happens when a prepaid plan is not renewed. Defaults for every prepaid plan; a plan can set its own under Edit details → More settings.',
                ['plans.tax_display', 'plans.grace_days', 'plans.number_retention_days', 'plans.reactivation_fee_cents', 'plans.autopay_hours_before'], 'prepaid'],
            'Postpaid plans' => ['Prices, and what happens when a postpaid bill is not paid. Defaults for every postpaid plan; a plan can set its own under Edit details → More settings.',
                ['plans.postpaid.tax_display', 'plans.postpaid.grace_days', 'plans.postpaid.suspended_days', 'plans.postpaid.number_retention_days', 'plans.postpaid.reactivation_fee_cents'], 'postpaid'],
        ],
    ];

    /** @return array<string, array{0: ?string, 1: list<string>, 2?: string}> */
    public static function sections(string $group): array
    {
        return self::SECTIONS[$group] ?? [self::GROUPS[$group] ?? $group => [null, array_keys(self::group($group))]];
    }
}
