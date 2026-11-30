<?php

namespace App\Auth;

use App\Console\Commands\E2ePrune;
use Laravel\Socialite\Two\GoogleProvider;

/**
 * The Google driver in the local environment only (AppServiceProvider): the browser tests (e2e/support.ts) stub
 * Google's consent page and come back with the code "e2e:" followed by the base64url JSON of a Google userinfo
 * profile (sub, email, email_verified, name). Such a code for an @e2e.test email and a sub that starts with "e2e-" is
 * read here instead of being sent to Google; every other code goes to Google as usual, so a forged code never carries
 * the sub of a real Google account. The state check of the real driver still runs.
 */
final class E2eGoogleProvider extends GoogleProvider
{
    /** Every stubbed sub starts with it. */
    public const SUB_PREFIX = 'e2e-';

    private const PREFIX = 'e2e:';

    /**
     * @param  string  $code
     * @return mixed
     */
    public function getAccessTokenResponse($code)
    {
        if ($this->profile($code) !== null) {
            return ['access_token' => $code];
        }

        return parent::getAccessTokenResponse($code);
    }

    /**
     * @param  string  $token
     * @return array<mixed>
     */
    protected function getUserByToken($token)
    {
        return $this->profile($token) ?? parent::getUserByToken($token);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function profile(mixed $code): ?array
    {
        if (! is_string($code) || ! str_starts_with($code, self::PREFIX)) {
            return null;
        }

        $json = base64_decode(strtr(mb_substr($code, mb_strlen(self::PREFIX)), '-_', '+/'), true);
        $profile = $json === false ? null : json_decode($json, true);
        if (! is_array($profile)) {
            return null;
        }

        $email = $profile['email'] ?? null;
        if (! is_string($email) || ! str_ends_with(mb_strtolower($email), '@'.E2ePrune::DOMAIN)) {
            return null;
        }

        $sub = $profile['sub'] ?? null;
        if (! is_string($sub) || ! str_starts_with($sub, self::SUB_PREFIX)) {
            return null;
        }

        /** @var array<string, mixed> $profile */
        return $profile;
    }
}
