<?php

declare(strict_types=1);

use Studeo\Identity\Support\UserAgentLabel;

it('names the browser and the system of a user agent', function (string $userAgent, string $label) {
    expect(UserAgentLabel::of($userAgent))->toBe($label);
})->with([
    'Chrome on macOS' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36', 'Chrome on macOS'],
    'Safari on macOS' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15', 'Safari on macOS'],
    'Safari on an iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1', 'Safari on iPhone'],
    'Safari on an iPad' => ['Mozilla/5.0 (iPad; CPU OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1', 'Safari on iPad'],
    'Chrome on an iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/126.0.6478.153 Mobile/15E148 Safari/604.1', 'Chrome on iPhone'],
    'Firefox on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:127.0) Gecko/20100101 Firefox/127.0', 'Firefox on Windows'],
    'Firefox on Linux' => ['Mozilla/5.0 (X11; Linux x86_64; rv:127.0) Gecko/20100101 Firefox/127.0', 'Firefox on Linux'],
    'Firefox on an iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/127.0 Mobile/15E148 Safari/605.1.15', 'Firefox on iPhone'],
    'Edge on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36 Edg/126.0.0.0', 'Edge on Windows'],
    'Opera on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36 OPR/111.0.0.0', 'Opera on Windows'],
    'Samsung Internet on Android' => ['Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/25.0 Chrome/121.0.0.0 Mobile Safari/537.36', 'Samsung Internet on Android'],
    'Chrome on Android' => ['Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Mobile Safari/537.36', 'Chrome on Android'],
    'Chrome on ChromeOS' => ['Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36', 'Chrome on ChromeOS'],
]);

it('names only the system when the browser is not known', function () {
    expect(UserAgentLabel::of('MyApp/1.0 (Android 14)'))->toBe('Android');
});

it('names only the browser when the system is not known', function () {
    expect(UserAgentLabel::of('Firefox/127.0'))->toBe('Firefox');
});

it('answers unknown device for an agent that names neither', function (?string $userAgent) {
    expect(UserAgentLabel::of($userAgent))->toBe('Unknown device');
})->with([
    'a missing agent' => [null],
    'an empty agent' => [''],
    'a command line client' => ['curl/8.4.0'],
    'free text' => ['ListUserSessionsActionTest'],
    'an app that only says Safari' => ['MyApp/2.1 CFNetwork/1494 Safari/605.1.15'],
]);

it('translates the words around the names and the text of an unknown device', function () {
    app()->setLocale('nl');
    app('translator')->addLines([
        '*.:browser on :platform' => ':browser op :platform',
        '*.Unknown device' => 'Onbekend apparaat',
    ], 'nl');

    expect(UserAgentLabel::of('Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:127.0) Gecko/20100101 Firefox/127.0'))->toBe('Firefox op Windows')
        ->and(UserAgentLabel::of(null))->toBe('Onbekend apparaat');
});
