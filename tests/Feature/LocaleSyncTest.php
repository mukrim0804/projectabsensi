<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class LocaleSyncTest extends TestCase
{
    use RefreshDatabase;

    private function findCookie(array $cookies, string $name): ?Cookie
    {
        foreach ($cookies as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }

        return null;
    }

    public function test_default_homepage_renders_indonesian(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('<html lang="id">', false);
        $response->assertSee('Dalam Kantor');
        $response->assertSee('Hapus Data Sekarang');
        $response->assertSee('Kirim Absensi');
        $response->assertSee('window.__I18N__', false);
        $response->assertSessionHas('app_locale', 'id');
    }

    public function test_query_param_lang_en_renders_english_and_sets_plain_mukrim_lang_cookie(): void
    {
        $response = $this->get('/?lang=en');

        $response->assertOk();
        $response->assertSee('<html lang="en">', false);
        $response->assertSee('Inside Office');
        $response->assertSee('Delete My Data Now');
        $response->assertSee('Submit Attendance');
        $response->assertSessionHas('app_locale', 'en');
        $response->assertPlainCookie('mukrim_lang', 'en');

        $cookie = $this->findCookie($response->headers->getCookies(), 'mukrim_lang');
        $this->assertNotNull($cookie);
        $this->assertSame('en', $cookie->getValue());
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain());
        $this->assertFalse($cookie->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
    }

    public function test_shared_unencrypted_mukrim_lang_cookie_renders_english_automatically(): void
    {
        $response = $this->withUnencryptedCookie('mukrim_lang', 'en')->get('/');

        $response->assertOk();
        $response->assertSee('<html lang="en">', false);
        $response->assertSee('Inside Office');
        $response->assertSee('Delete My Data Now');
        $response->assertSee('HR VERIFICATION MODE', false);
        $response->assertSessionHas('app_locale', 'en');

        $stateRes = $this->withUnencryptedCookie('mukrim_lang', 'en')->getJson('/api/attendance/state');
        $stateRes->assertOk()
            ->assertJsonPath('state.presets.0.label', 'Inside Office')
            ->assertJsonPath('state.presets.1.label', 'Outside Radius')
            ->assertJsonPath('state.presets.2.label', 'Out of Town');
    }

    public function test_lang_switch_route_switches_back_to_id_sets_plain_cookie_and_strips_lang_query(): void
    {
        $response = $this->withUnencryptedCookie('mukrim_lang', 'en')
            ->from('/?lang=en&tab=audit')
            ->get('/lang/id');

        $response->assertRedirect('/?tab=audit');
        $response->assertSessionHas('app_locale', 'id');
        $response->assertPlainCookie('mukrim_lang', 'id');

        $cookie = $this->findCookie($response->headers->getCookies(), 'mukrim_lang');
        $this->assertNotNull($cookie);
        $this->assertSame('id', $cookie->getValue());
        $this->assertFalse($cookie->isHttpOnly());
    }

    public function test_shared_cookie_uses_dot_mukrim_domain_and_secure_flag_on_subdomain(): void
    {
        $response = $this->get('https://absen.mukrim.my.id/?lang=en');

        $response->assertOk();
        $cookie = $this->findCookie($response->headers->getCookies(), 'mukrim_lang');
        $this->assertNotNull($cookie);
        $this->assertSame('en', $cookie->getValue());
        $this->assertSame('.mukrim.my.id', $cookie->getDomain());
        $this->assertTrue($cookie->isSecure());
        $this->assertFalse($cookie->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
    }
}
