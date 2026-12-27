<?php

use App\Support\Translations\TranslationCatalogInspector;

/*
 * How the public site speaks to its reader (lang/README.md, "How the texts speak"): politely in every language whose
 * sites have a polite form in everyday use, and in the language's own script. A translation that slips to the informal
 * "you", or a Serbian line in Latin letters, reads as if another site had written it.
 */

/**
 * The informal "you" of each language that addresses the reader politely, in the forms that mean nothing else there:
 * Czech "ty" is also "those" and Greek "σε" also "in", so neither can tell. Brazilian Portuguese speaks to everyone as
 * "você", and Japanese has no such word to look for.
 */
const INFORMAL_ADDRESS = [
    'ru' => 'ты|тебя|тебе|тобой|тво(?:й|я|ё|е|и|его|ему|ей|их|им|ими|ю)',
    'uk' => 'ти|тебе|тобі|тобою|твій|тво(?:я|є|ї|го|єму|їй|їх|їм|їми|ю)',
    'bg' => 'ти|теб|тебе|тво(?:й|ят|я|ята|е|ето|и|ите)',
    'mk' => 'ти|тебе|тво(?:ј|јот|ја|јата|е|ето|и|ите)',
    'sr' => 'тебе|теби|тобом|тво(?:ј|ја|је|ји|јих|јим|јој|ју|г|м)',
    'hr' => 'tebe|tebi|tobom|tvo(?:j|ja|je|ji|jih|jim|joj|ju|g|m)',
    'bs' => 'tebe|tebi|tobom|tvo(?:j|ja|je|ji|jih|jim|joj|ju|g|m)',
    'cnr' => 'tebe|tebi|tobom|tvo(?:j|ja|je|ji|jih|jim|joj|ju|g|m)',
    'sl' => 'tebe|tebi|teboj|tvoj\w*',
    'cs' => 'tě|tebe|tobě|tebou|tvůj|tvoje|tvoji|tvé|tvého|tvému|tvou|tvých|tvým|tvými',
    'sk' => 'ty|ťa|teba|tebe|tebou|tvoj\w*',
    'de' => 'du|dich|dir|dein\w*',
    'nl' => 'je|jij|jou|jouw',
    'fr' => 'tu|te|toi|ton|ta|tes|t[’\']\w+',
    'es' => 'tú|tu|tus|te|ti|contigo',
    'it' => 'tu|tuo|tua|tuoi|tue|ti|te',
    'pt' => 'tu|teu|tua|teus|tuas|te|ti|contigo',
    'ro' => 'tu|te|tău|ta|tăi|tale|îți|ție|tine',
    'et' => 'sina|sa|sind|sinu|su|sul|sulle|sinul|sinult',
    'hu' => 'te|téged|neked|tőled|veled',
    'lt' => 'tu|tavo|tau|tave|tavimi',
    'lv' => 'tu|tavs|tava|tavu|tavi|tavas|tavus|tavā|tev|tevi',
    'el' => 'εσύ|εσένα|σου',
    'tr' => 'sen|senin|sana|seni|sende|senden',
    'sq' => 'ti|ty|yt|tënd|tëndin|tënde',
    'ka' => 'შენ|შენი|შენს|შენთვის|შენგან',
    'hi' => 'तू|तुम|तुम्हें|तुम्हारा|तुम्हारे|तुम्हारी',
    'bn' => 'তুমি|তোমার|তোমাকে|তোমরা',
    'ur' => 'تم|تمہیں|تمہارا|تمہارے|تمہاری',
    'id' => 'kamu|kau|engkau',
    'ms' => 'kamu|awak|engkau',
    'zh' => '你',
];

/**
 * Every text the public site, its emails and its pushes hold in this language, by its key. The admin is in English.
 *
 * @return array<string, string>
 */
function publicTextsIn(string $locale): array
{
    $inspector = app(TranslationCatalogInspector::class);
    $texts = [];

    foreach (array_diff($inspector->catalogsIn($locale), ['admin']) as $catalog) {
        foreach ($inspector->lines($locale, $catalog) as $key => $line) {
            $texts["{$catalog}.{$key}"] = $line;
        }
    }

    foreach (config('push_messages') as $kind => $fields) {
        foreach (['title', 'body'] as $field) {
            $texts["push_messages.{$kind}.{$field}"] = $fields[$field][$locale];
        }
    }

    return $texts;
}

it('addresses the reader politely', function (string $locale) {
    $boundary = $locale === 'zh' ? '' : '(?<![\p{L}\p{M}\p{N}])';
    $after = $locale === 'zh' ? '' : '(?![\p{L}\p{M}\p{N}])';
    $informal = array_filter(publicTextsIn($locale), fn (string $text): bool => preg_match('~'.$boundary.'(?:'.INFORMAL_ADDRESS[$locale].')'.$after.'~iu', $text) === 1);

    expect($informal)->toBe([]);
})->with(array_keys(INFORMAL_ADDRESS));

it('says for every language whether it has a polite form to hold it to', function () {
    $none = 'no polite form in the everyday language of sites';
    $told = 'one way to address a reader, which is polite as it is';
    $kept = [
        'en' => $none, 'pl' => $none, 'fi' => $none, 'sv' => $none, 'nb' => $none, 'da' => $none, 'is' => $none, 'he' => $none, 'fil' => $none,
        'ar' => $told, 'th' => $told, 'vi' => $told, 'ja' => 'politeness is in the verbs',
    ];

    expect([...array_keys(INFORMAL_ADDRESS), ...array_keys($kept)])->toEqualCanonicalizing(supportedLocales());
});

it('is written in its language\'s own script', function (string $locale) {
    $english = publicTextsIn('en');
    $latin = [];

    foreach (publicTextsIn($locale) as $key => $text) {
        // A name written as in English — GIF, Safari, Instagram — stays in its own letters, and so do these three.
        $words = fn (string $line): array => preg_match_all('~\p{Latin}{2,}~u', (string) preg_replace('~:\w+|\{\w+\}~', '', mb_strtolower($line)), $found) ? $found[0] : [];
        $foreign = array_values(array_diff($words($text), $words($english[$key]), ['cookie', 'kb', 'url']));

        if ($foreign !== []) {
            $latin[$key] = implode(' ', $foreign);
        }
    }

    expect($latin)->toBe([]);
})->with(fn (): array => array_values(array_filter(
    translatedLocales(),
    fn (string $locale): bool => preg_match('~\p{Cyrillic}~u', localesConfig()['supported'][$locale]['native']) === 1,
)));

it('writes Montenegrin in Latin letters', function () {
    expect(array_filter(publicTextsIn('cnr'), fn (string $text): bool => preg_match('~\p{Cyrillic}~u', $text) === 1))->toBe([]);
});
