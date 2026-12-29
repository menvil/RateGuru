<?php

return [
    'greeting' => 'Halló, :name!',
    'salutation' => 'Kveðja, :app',
    'fallback_greeting' => 'Halló!',
    'error_greeting' => 'Eitthvað fór úrskeiðis.',
    'rights_reserved' => 'Allur réttur áskilinn.',
    'action_fallback' => 'Ef hnappurinn „:action“ virkar ekki skaltu afrita þennan tengil í vafrann þinn:',

    'verify' => [
        'subject' => 'Staðfestu netfangið þitt',
        'line' => 'Staðfestu netfangið þitt til að ljúka uppsetningu aðgangsins.',
        'action' => 'Staðfesta netfang',
        'expires' => 'Aðgangi sem er ekki staðfestur innan :days daga frá skráningu er eytt.',
        'ignore' => 'Ef þú stofnaðir ekki aðgang þarftu ekki að gera neitt.',
    ],

    'reset' => [
        'subject' => 'Endurstilltu lykilorðið þitt',
        'line' => 'Okkur barst beiðni um að endurstilla lykilorðið fyrir aðganginn þinn.',
        'action' => 'Endurstilla lykilorð',
        'expire' => 'Þessi tengill til að endurstilla lykilorð rennur út eftir :count mín.',
        'ignore' => 'Ef þetta varst ekki þú þarftu ekki að gera neitt.',
    ],

    'contact' => [
        'subject' => 'Ný skilaboð af vefnum: :subject',
        'heading' => 'Ný skilaboð af síðunni „Hafa samband“',
        'name' => 'Nafn',
        'email' => 'Netfang',
        'message_subject' => 'Efni',
        'body' => 'Skilaboð',
    ],

    'challenge_prize' => [
        'subject' => 'Vinningurinn þinn frá :site er tilbúinn',
        'line' => 'Vel gert! Þú laukst áskoruninni „:challenge“. Hér er vinningurinn þinn:',
        'action' => 'Skoða vinninginn',
    ],
    'email_changed' => [
        'subject' => 'Netfanginu þínu á :site var breytt',
        'line' => 'Netfangi :site-aðgangsins þíns var breytt í :email.',
        'not_you' => 'Ef þetta varst ekki þú skaltu skrá þig inn og breyta því strax til baka. Ef þú kemst ekki inn, skrifaðu okkur: :contact',
        'action' => 'Opna prófílinn þinn',
    ],

    'social' => [
        'account' => 'Aðgangur hjá :provider: :email',
        'action' => 'Skoða tengda aðganga',
        'connected' => [
            'subject' => ':provider var tengt við aðganginn þinn',
            'line' => 'Aðgangur hjá :provider var tengdur við aðganginn þinn á :site. Nú er hægt að nota hann til innskráningar.',
            'not_you' => 'Ef þetta varst ekki þú skaltu opna prófílinn þinn og aftengja þennan aðgang strax.',
        ],
        'disconnected' => [
            'subject' => ':provider var aftengt frá aðganginum þínum',
            'line' => 'Aðgangur hjá :provider var aftengdur frá aðganginum þínum á :site. Ekki er lengur hægt að nota hann til innskráningar.',
            'not_you' => 'Ef þetta varst ekki þú skaltu skrá þig inn og athuga tengda aðganga og lykilorðið þitt.',
        ],
    ],
    'set_password' => [
        'subject' => 'Settu lykilorð fyrir aðganginn þinn',
        'line' => 'Þú baðst um að fá að setja lykilorð fyrir aðganginn þinn. Eftir það geturðu líka skráð þig inn með netfangi og lykilorði.',
        'action' => 'Setja lykilorð',
        'expire' => 'Þessi tengill rennur út eftir :count mín.',
    ],
];
