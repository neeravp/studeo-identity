<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Studeo\Identity\Support\EmailChangeLinks;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
    config()->set('auth.verification.expire', 30);
    config()->set('identity.email_change.cooling_off_hours', 5);
});

it('makes a confirm link that is signed and ends after the verification lifetime', function () {
    $links = app(EmailChangeLinks::class);
    $url = $links->confirmUrl(7);

    $parsedPath = parse_url($url, PHP_URL_PATH);
    expect($parsedPath)->toBe('/identity/email-change/7/confirm');

    $query = parse_url($url, PHP_URL_QUERY);
    expect($query)->toBeString();

    parse_str((string) $query, $params);
    $expectedExpires = (string) Carbon::parse('2026-11-06 10:30:00')->timestamp;
    expect($params)->toHaveKey('expires')
        ->and($params['expires'])->toBe($expectedExpires);

    expect(URL::hasValidSignature(Request::create($url)))->toBeTrue();
});

it('makes a cancel link that is signed and ends after the confirm window, the cooling-off period and one day', function () {
    $links = app(EmailChangeLinks::class);
    $url = $links->cancelUrl(7);

    $parsedPath = parse_url($url, PHP_URL_PATH);
    expect($parsedPath)->toBe('/identity/email-change/7/cancel');

    $query = parse_url($url, PHP_URL_QUERY);
    expect($query)->toBeString();

    parse_str((string) $query, $params);
    $expectedExpires = (string) Carbon::parse('2026-11-06 10:00:00')->addMinutes(30 + 300 + 1440)->timestamp;
    expect($params)->toHaveKey('expires')
        ->and($params['expires'])->toBe($expectedExpires);

    expect(URL::hasValidSignature(Request::create($url)))->toBeTrue();
});

it('ends the cancel link with the confirm window alone plus one day when the cooling-off period is 0', function () {
    config()->set('identity.email_change.cooling_off_hours', 0);

    $links = app(EmailChangeLinks::class);
    $url = $links->cancelUrl(7);

    $parsedPath = parse_url($url, PHP_URL_PATH);
    expect($parsedPath)->toBe('/identity/email-change/7/cancel');

    $query = parse_url($url, PHP_URL_QUERY);
    expect($query)->toBeString();

    parse_str((string) $query, $params);
    $expectedExpires = (string) Carbon::parse('2026-11-06 10:00:00')->addMinutes(30 + 1440)->timestamp;
    expect($params)->toHaveKey('expires')
        ->and($params['expires'])->toBe($expectedExpires);

    expect(URL::hasValidSignature(Request::create($url)))->toBeTrue();
});
