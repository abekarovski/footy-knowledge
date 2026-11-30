<?php

use Illuminate\Support\Str;

it('sets reverb and every REVERB key in .env.example', function () {
    $env = file_get_contents(dirname(__DIR__, 2).'/.env.example');

    expect($env)->toContain("\nBROADCAST_CONNECTION=reverb\n");
    foreach (['REVERB_APP_ID', 'REVERB_APP_KEY', 'REVERB_APP_SECRET', 'REVERB_HOST', 'REVERB_PORT', 'REVERB_SCHEME', 'REVERB_CLIENT_PORT'] as $key) {
        expect($env)->toMatch('/^'.$key.'=/m');
    }
    expect($env)->toContain("\nREVERB_HOST=reverb\n")
        ->and($env)->toContain("\nREVERB_PORT=8080\n")
        ->and($env)->toContain("\nREVERB_SCHEME=http\n");
});

it('falls back to the reverb connection in config/broadcasting.php', function () {
    expect(file_get_contents(dirname(__DIR__, 2).'/config/broadcasting.php'))->toContain("env('BROADCAST_CONNECTION', 'reverb')");
});

it('pins the null broadcaster and the sync queue in phpunit.xml', function () {
    $xml = file_get_contents(dirname(__DIR__, 2).'/phpunit.xml');

    expect($xml)->toContain('<env name="BROADCAST_CONNECTION" value="null"/>')
        ->and($xml)->toContain('<env name="QUEUE_CONNECTION" value="sync"/>');
});

/** The allowed origins config/reverb.php yields for an APP_URL, read the way the config reads it. */
function allowedOriginsFor(string $appUrl): array
{
    $before = [getenv('APP_URL'), $_ENV['APP_URL'] ?? null, $_SERVER['APP_URL'] ?? null];
    putenv('APP_URL='.$appUrl);
    $_ENV['APP_URL'] = $_SERVER['APP_URL'] = $appUrl;

    try {
        $config = require dirname(__DIR__, 2).'/config/reverb.php';
    } finally {
        $before[0] === false ? putenv('APP_URL') : putenv('APP_URL='.$before[0]);
        foreach (['_ENV' => $before[1], '_SERVER' => $before[2]] as $name => $value) {
            if ($value === null) {
                unset($GLOBALS[$name]['APP_URL']);
            } else {
                $GLOBALS[$name]['APP_URL'] = $value;
            }
        }
    }

    return $config['apps']['apps'][0]['allowed_origins'];
}

/** Reverb's own check (Server::verifyOrigin): the Origin header's host against every allowed origin. */
function reverbAllows(array $allowedOrigins, ?string $origin): bool
{
    $host = parse_url((string) $origin, PHP_URL_HOST);
    foreach ($allowedOrigins as $allowed) {
        if (Str::is($allowed, $host)) {
            return true;
        }
    }

    return false;
}

it('allows only the host of APP_URL as the origin', function () {
    $allowed = allowedOriginsFor('https://local-footy-knowledge.com');

    expect(reverbAllows($allowed, 'https://local-footy-knowledge.com'))->toBeTrue()
        ->and(reverbAllows($allowed, 'https://evil.example'))->toBeFalse()
        ->and(reverbAllows($allowed, null))->toBeFalse()
        ->and(reverbAllows($allowed, ''))->toBeFalse();
});

it('allows no origin at all, a missing one included, when APP_URL has no host', function () {
    foreach (['', 'not a url', '/just/a/path'] as $appUrl) {
        $allowed = allowedOriginsFor($appUrl);

        expect(reverbAllows($allowed, null), "APP_URL '{$appUrl}': no Origin header")->toBeFalse()
            ->and(reverbAllows($allowed, ''), "APP_URL '{$appUrl}': empty Origin")->toBeFalse()
            ->and(reverbAllows($allowed, 'https://local-footy-knowledge.com'), "APP_URL '{$appUrl}': a real origin")->toBeFalse();
    }
});
