<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkClient;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkItemPage;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkItemPageParser;
use UAMSWeb\Aether\MediaEmbeds\Podcasts\HealthTalk\HealthTalkSpeaker;

/**
 * UAMS-Web/aether-media-embeds#70: reading the guest-list names from an item's
 * JSON form and pairing them with the speakers on its page.
 *
 * @command vendor/bin/pest tests/Unit/Podcasts/HealthTalkGuestNameParsingTest.php
 */

/**
 * The guest-list names read from these extra fields.
 *
 * @return list<string>
 */
function healthTalkGuestNamesFrom(mixed $fields): array
{
    return new HealthTalkItemPageParser()->guestNames(json_encode(['item' => ['extra_fields' => $fields]], JSON_THROW_ON_ERROR));
}

/**
 * The guest-list names the speakers end up with, or null when the lists do not pair.
 *
 * @param  list<string>  $speakers
 * @param  list<string>  $guestNames
 * @return list<string|null>|null
 */
function healthTalkPaired(array $speakers, array $guestNames): ?array
{
    $page = new HealthTalkItemPage(
        array_map(static fn (string $name): HealthTalkSpeaker => new HealthTalkSpeaker($name, 'slug'), $speakers),
        '<p>Text.</p>'
    )->withGuestNames($guestNames);

    if (! $page instanceof HealthTalkItemPage) {
        return null;
    }

    expect($page->guestNamesRead)->toBeTrue()
        ->and($page->transcriptHtml)->toBe('<p>Text.</p>')
        ->and(array_map(static fn (HealthTalkSpeaker $speaker): ?string => $speaker->providerSlug, $page->speakers))->each->toBe('slug')
        ->and(array_map(static fn (HealthTalkSpeaker $speaker): string => $speaker->name, $page->speakers))->toBe($speakers);

    return array_map(static fn (HealthTalkSpeaker $speaker): ?string => $speaker->guestName, $page->speakers);
}

it('finds the Doctors field by its ID or its name, wherever it is listed', function (mixed $fields): void {
    expect(healthTalkGuestNamesFrom($fields))->toBe(['Quill, Harper', 'Roe, Jo']);
})->with([
    'by ID, in an object' => [['9' => ['id' => '1', 'value' => 'x'], '7' => ['id' => '1837', 'value' => 'Quill, Harper;Roe, Jo']]],
    'by ID, in a list' => [[['id' => '1837', 'name' => 'Renamed', 'value' => ' Quill, Harper ; Roe, Jo ;']]],
    'around empty names' => [[['id' => '1837', 'value' => ';Quill, Harper;;Roe, Jo']]],
    'by name' => [[['id' => '2', 'name' => 'Doctors', 'value' => 'Quill,  Harper;Roe, Jo']]],
    'the ID before the name' => [[['id' => '2', 'name' => 'Doctors', 'value' => 'Other, One'], ['id' => '1837', 'value' => 'Quill, Harper;Roe, Jo']]],
    'after entries that are not fields' => [['x', ['id' => '1837', 'value' => 5], ['id' => '1837', 'value' => 'Quill, Harper;Roe, Jo']]],
]);

it('reads no guest-list name where the JSON carries none', function (string $json): void {
    expect(new HealthTalkItemPageParser()->guestNames($json))->toBe([]);
})->with([
    'not JSON' => ['<html>page</html>'],
    'not an object' => ['"text"'],
    'no item' => ['{}'],
    'an item that is text' => ['{"item":"x"}'],
    'no extra fields' => ['{"item":{}}'],
    'extra fields that are text' => ['{"item":{"extra_fields":"x"}}'],
    'no Doctors field' => ['{"item":{"extra_fields":[{"id":"1838","name":"Featured Speaker","value":"Harper Quill"}]}}'],
    'an empty Doctors value' => ['{"item":{"extra_fields":[{"id":"1837","value":" ; "}]}}'],
]);

it('pairs speakers with guest-list names by position when each pair shares a last name', function (string $speaker, string $guest): void {
    expect(healthTalkPaired([$speaker, 'Jo Roe, MD'], [$guest, 'Roe, Jo']))->toBe([$guest, 'Roe, Jo']);
})->with([
    'credentials' => ['Harper Quill, MD, PhD', 'Quill, Harper'],
    'no credentials' => ['Harper Quill', 'Quill, Harper'],
    'letter case' => ['HARPER QUILL, MD', 'quill, Harper'],
    'another given name' => ['Harry Quill', 'Quill, Harper'],
    'a two-word last name' => ['Harper Van Quill, MD', 'Van Quill, Harper'],
    'a suffix in both' => ['Harper Quill Jr., MD', 'Quill Jr., Harper'],
    'a suffix on the page only' => ['Harper Quill III', 'Quill, Harper'],
    'a suffix on the list only' => ['Harper Quill, MD', 'Quill Sr, Harper'],
    'two suffixes and a space before the comma' => ['Harper Quill Jr. III , MD', 'Quill, Harper'],
]);

it('pairs nothing when the lists differ in length or a pair shares no last name', function (array $speakers, array $guests): void {
    /** @var list<string> $speakers */
    /** @var list<string> $guests */
    expect(healthTalkPaired($speakers, $guests))->toBeNull();
})->with([
    'a name too few' => [['Harper Quill', 'Jo Roe'], ['Quill, Harper']],
    'a name too many' => [['Harper Quill'], ['Quill, Harper', 'Roe, Jo']],
    'another last name' => [['Harper Quill'], ['Quilt, Harper']],
    'the order swapped' => [['Harper Quill', 'Jo Roe'], ['Roe, Jo', 'Quill, Harper']],
    'the second pair only' => [['Harper Quill', 'Jo Roe'], ['Quill, Harper', 'Poe, Jo']],
    'half a two-word last name' => [['Harper Quill, MD'], ['Van Quill, Harper']],
    'no last name' => [['Harper Quill'], [', Harper']],
]);

it('asks for the JSON form of an item page', function (string $pattern, string $url): void {
    $sent = [];
    $http = new HttpFactory;
    $http->fake(function (Request $request) use (&$sent): mixed {
        $sent[] = $request->url();

        return HttpFactory::response('{}', 200);
    });

    expect(new HealthTalkClient($http, 'https://pages.example.test/feed', $pattern, 5)->itemJson('a b'))->toBe('{}')
        ->and($sent)->toBe([$url]);
})->with([
    'no query' => ['https://pages.example.test/item/%s', 'https://pages.example.test/item/a%20b?format=json'],
    'a query already' => ['https://pages.example.test/item/%s?view=full', 'https://pages.example.test/item/a%20b?view=full&format=json'],
]);
