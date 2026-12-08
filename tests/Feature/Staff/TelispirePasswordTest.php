<?php

namespace Tests\Feature\Staff;

use App\Integrations\Integrations;
use App\Integrations\TelispirePassword;
use App\Models\Integration;
use App\Models\SettingChange;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Telispire password rotation (owner, Dec 8 2026): every 1st of the month; never loses the password. */
class TelispirePasswordTest extends StaffTestCase
{
    private const NS = 'http://schemas.xmlsoap.org/soap/envelope/';

    private function soap(string $op, string $ns, string $inner): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="'.self::NS.'"><soap:Body><'.$op.'Response xmlns="'.$ns.'">'.$inner.'</'.$op.'Response></soap:Body></soap:Envelope>';
    }

    private function changed(bool $error = false): string
    {
        return $this->soap('ChangePassword', 'http://tempuri.org/', '<hasError>'.($error ? 'true' : 'false').'</hasError><errorMessage>'.($error ? 'Password was used before' : '').'</errorMessage><passwordExpires>2027-01-31T00:00:00</passwordExpires>');
    }

    private function validated(string $answer = 'OK'): string
    {
        return $this->soap('ValidateUser', 'urn:telispire:MdnServices', '<ValidateUserResult>'.$answer.'</ValidateUserResult>');
    }

    /** The owner entered the password on the page on $at. */
    private function setUpKeys(string $at): void
    {
        config(['suppliers.telispire.username' => 'eco-user', 'suppliers.telispire.password' => 'Old-Password-1']);
        Integration::create(['key' => 'telispire', 'secrets' => [TelispirePassword::ENV => 'Old-Password-1'],
            'secrets_meta' => [TelispirePassword::ENV => ['length' => 14, 'by' => 'Owner', 'at' => Carbon::parse($at)->toIso8601String()]]]);
    }

    private function fake(array $membership, array $mdn = []): void
    {
        $m = Http::sequence();
        foreach ($membership as $b) {
            $m = $m->push($b, 200, ['Content-Type' => 'text/xml']);
        }
        $v = Http::sequence()->whenEmpty(Http::response($this->validated(), 200, ['Content-Type' => 'text/xml']));
        foreach ($mdn as $b) {
            $v = $v->push($b, 200, ['Content-Type' => 'text/xml']);
        }
        Http::fake(['*/membership.asmx' => $m, '*/mdnservices.asmx' => $v]);
    }

    public function test_not_due_mid_month_nothing_is_sent(): void
    {
        Carbon::setTestNow('2026-12-15 04:23:00');
        $this->setUpKeys('2026-12-08 10:00');
        Http::fake();
        $this->artisan('telispire:rotate-password')->expectsOutputToContain('Not due')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_on_the_first_the_password_is_changed_kept_encrypted_and_checked(): void
    {
        Carbon::setTestNow('2027-01-01 04:23:00');
        $this->setUpKeys('2026-12-08 10:00');
        $this->fake([$this->changed()]);

        $this->artisan('telispire:rotate-password')->expectsOutputToContain('Password changed')->doesntExpectOutputToContain('Old-Password-1')->assertSuccessful();

        $new = (string) config('suppliers.telispire.password');
        $this->assertNotSame('Old-Password-1', $new);
        $this->assertSame(20, strlen($new));
        $row = Integration::where('key', 'telispire')->sole();
        $this->assertSame($new, $row->secrets[TelispirePassword::ENV]);
        $this->assertArrayNotHasKey(TelispirePassword::PENDING, $row->secrets);
        $this->assertSame('2027-01-31T00:00:00', $row->secrets_meta[TelispirePassword::ENV]['expires']);
        $this->assertStringNotContainsString($new, (string) DB::table('integrations')->where('key', 'telispire')->value('secrets'));
        $this->assertStringContainsString('monthly change', SettingChange::sole()->reason);
        $this->assertStringNotContainsString($new, SettingChange::sole()->new_value);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'membership.asmx') && $r->hasHeader('SOAPAction', '"http://tempuri.org/ChangePassword"')
            && str_contains($r->body(), '<password>Old-Password-1</password>') && str_contains($r->body(), '<newPassword>'.htmlspecialchars($new, ENT_XML1 | ENT_QUOTES).'</newPassword>'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'mdnservices.asmx') && str_contains($r->body(), 'ValidateUser'));

        // Applied again on a later request (from the database, decrypted).
        config(['suppliers.telispire.password' => 'from-env']);
        Integrations::forget();
        Integrations::apply();
        $this->assertSame($new, config('suppliers.telispire.password'));

        // A second run the same day changes nothing.
        $this->artisan('telispire:rotate-password')->expectsOutputToContain('Not due');
    }

    public function test_a_missed_first_is_caught_up(): void
    {
        Carbon::setTestNow('2027-01-03 04:23:00');
        $this->setUpKeys('2026-12-05 10:00');   // 29 days ago
        $this->fake([$this->changed()]);
        $this->artisan('telispire:rotate-password')->expectsOutputToContain('Password changed')->assertSuccessful();
        $this->assertNotSame('Old-Password-1', config('suppliers.telispire.password'));
    }

    public function test_a_refused_change_keeps_the_current_password(): void
    {
        Carbon::setTestNow('2027-01-01 04:23:00');
        $this->setUpKeys('2026-12-08 10:00');
        $this->fake([$this->changed(true)]);
        $this->artisan('telispire:rotate-password')->expectsOutputToContain('Telispire refused the change')->expectsOutputToContain('Password was used before')->assertFailed();
        $row = Integration::where('key', 'telispire')->sole();
        $this->assertSame('Old-Password-1', $row->secrets[TelispirePassword::ENV]);
        $this->assertArrayNotHasKey(TelispirePassword::PENDING, $row->secrets);
    }

    public function test_a_lost_answer_is_resolved_by_the_next_run(): void
    {
        Carbon::setTestNow('2027-01-01 04:23:00');
        $this->setUpKeys('2026-12-08 10:00');
        Http::fake(['*/membership.asmx' => fn () => throw new \Illuminate\Http\Client\ConnectionException('timed out'),
            '*/mdnservices.asmx' => Http::response($this->validated(), 200, ['Content-Type' => 'text/xml'])]);
        $this->artisan('telispire:rotate-password')->expectsOutputToContain('No answer from Telispire')->assertFailed();
        $row = Integration::where('key', 'telispire')->sole();
        $pending = $row->secrets[TelispirePassword::PENDING];
        $this->assertSame('Old-Password-1', $row->secrets[TelispirePassword::ENV]);

        // Next run: the pending password signs in, so Telispire had changed it.
        $this->fake([], [$this->validated()]);
        $this->artisan('telispire:rotate-password')->expectsOutputToContain('its answer was lost')->assertSuccessful();
        $this->assertSame($pending, Integration::where('key', 'telispire')->sole()->secrets[TelispirePassword::ENV]);
        $this->assertSame($pending, config('suppliers.telispire.password'));
    }

    public function test_staff_change_it_now_with_the_authenticator_code(): void
    {
        Carbon::setTestNow('2026-12-15 10:00:00');
        $user = $this->staff('admin');
        $this->setUpKeys('2026-12-08 10:00');
        $this->fake([$this->changed()]);
        $this->get('/settings/integrations/telispire')->assertSee('Password change')->assertSee('2027-01-01 04:23')->assertDontSee('Old-Password-1');

        $this->post('/settings/integrations/telispire/password', ['code' => '000000', 'reason' => 'test now'])->assertSessionHasErrors('code');
        $code = app(\App\Staff\TwoFactor::class)->currentCode($user->two_factor_secret);
        $this->post('/settings/integrations/telispire/password', ['code' => $code, 'reason' => 'test now'])
            ->assertRedirect(route('staff.integrations.show', 'telispire'))->assertSessionHas('ok');
        $this->assertNotSame('Old-Password-1', config('suppliers.telispire.password'));
        $this->get('/settings/integrations/telispire')->assertSee('Password changed')->assertDontSee((string) config('suppliers.telispire.password'));
    }

    public function test_generated_passwords_mix_every_kind_of_character(): void
    {
        foreach (range(1, 50) as $i) {
            $p = TelispirePassword::generate();
            $this->assertMatchesRegularExpression('/^(?=.*[A-Z])(?=.*[a-z])(?=.*\d)(?=.*[!#$%*\-_=+?]).{20}$/', $p);
        }
    }
}
