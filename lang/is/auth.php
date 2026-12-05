<?php

return [
    'failed' => 'Þessar innskráningarupplýsingar passa ekki við skrár okkar.',
    'password' => 'Lykilorðið sem var slegið inn er rangt.',
    'throttle' => 'Of margar innskráningartilraunir. Reyndu aftur eftir :seconds sekúndur.',
    'username_unavailable' => 'Ekki tókst að búa til einkvæmt notandanafn. Prófaðu annað nafn.',
    'session_ended' => 'Lotunni þinni lauk vegna þess að innskráningarupplýsingum þessa aðgangs var breytt. Skráðu þig inn aftur.',

    'prompts' => [
        'no_account' => 'Ertu ekki með aðgang?',
        'have_account' => 'Ertu nú þegar með aðgang?',
        'remembered_password' => 'Manstu lykilorðið?',
    ],

    'fields' => [
        'name' => 'Nafn',
        'username' => 'Notandanafn',
        'email' => 'Netfang',
        'password' => 'Lykilorð',
        'password_confirmation' => 'Staðfestu lykilorð',
    ],

    'login' => [
        'title' => 'Innskráning',
        'action' => 'Skrá inn',
        'remember' => 'Muna eftir mér',
        'forgot_password' => 'Gleymdirðu lykilorðinu?',
    ],

    'register' => [
        'title' => 'Nýskráning',
        'action' => 'Nýskrá',
        'refused' => 'Ekki tókst að ljúka skráningunni. Reyndu aftur síðar.',
        'javascript_required' => 'Öryggisathugunin hlóðst ekki. Kveiktu á JavaScript eða endurhlaðaðu síðuna til að ljúka skráningunni.',
        'age_terms' => 'Ég er 18 ára eða eldri og samþykki :terms og :privacy.',
        'age_terms_required' => 'Staðfestu að þú sért 18 ára eða eldri og samþykkir notkunarskilmálana og persónuverndarstefnuna.',
        'terms_link' => 'notkunarskilmálana',
        'privacy_link' => 'persónuverndarstefnuna',
    ],

    'divider' => 'eða',

    'email_first' => [

        'continue' => 'Halda áfram',

        'change' => 'Breyta',

        'signs_in_with' => 'Þetta netfang skráir sig inn með :provider.',

        'failed' => 'Ekki tókst að athuga netfangið. Reyndu aftur.',

        'too_many' => 'Of margar tilraunir. Bíddu í mínútu og reyndu aftur.',

    ],

    'forgot_password' => [
        'title' => 'Endurstilla lykilorð',
        'intro' => 'Gleymdirðu lykilorðinu? Ekkert mál. Gefðu okkur upp netfangið þitt og við sendum þér tölvupóst með hlekk til að endurstilla lykilorðið svo þú getir valið nýtt.',
        'action' => 'Senda hlekk til að endurstilla lykilorð',
    ],

    'reset_password' => [
        'action' => 'Endurstilla lykilorð',
    ],

    'confirm_password' => [
        'intro' => 'Þetta er öruggt svæði forritsins. Staðfestu lykilorðið þitt áður en þú heldur áfram.',
        'action' => 'Staðfesta',
    ],

    'confirm_identity' => [
        'intro' => 'Til að gæta öryggis þíns skaltu staðfesta að þetta sért þú: skráðu þig aftur inn með aðgangi sem er tengdur prófílnum þínum.',
        'continue_with' => 'Halda áfram með :provider',
        'mismatch' => 'Þessi :provider-aðgangur er ekki sá sem er tengdur prófílnum þínum.',
        'no_method' => 'Aðgangurinn þinn er hvorki með lykilorð né innskráningu sem virkar núna. Settu fyrst lykilorð — við sendum þér hlekk í tölvupósti.',
        'confirmed' => 'Staðfest. Þú getur haldið áfram núna.',
    ],

    'verify_email' => [
        'intro' => 'Takk fyrir að skrá þig! Áður en þú byrjar, gætirðu staðfest netfangið þitt með því að smella á hlekkinn sem við vorum að senda þér í tölvupósti? Ef þú fékkst ekki tölvupóstinn sendum við þér gjarnan annan.',
        'link_sent' => 'Nýr staðfestingartengill hefur verið sendur á núverandi netfangið þitt.',
        'resend' => 'Senda staðfestingarpóst aftur',
        'confirmed' => 'Netfangið þitt hefur verið staðfest.',
        'link_expired' => 'Þessi staðfestingartengill er útrunninn. Biddu um nýjan hér fyrir neðan.',
        'throttled' => 'Þú getur beðið um nýjan tengil eftir :minutes mín.',
        'notice_changed_address' => 'Staðfestu nýja netfangið þitt, :email, til að geta sett inn færslur, skrifað athugasemdir, kosið og fylgst með öðrum. Ef þú ert ekki með tengil skaltu biðja um nýjan.',
    ],

    'social' => [
        'continue_with' => 'Halda áfram með :provider',
        'age_terms' => 'Með því að halda áfram staðfestir þú að þú sért 18 ára eða eldri og samþykkir :terms og :privacy.',
        'unavailable' => 'Innskráning með :provider er ekki í boði eins og er.',
        'unavailable_notice' => 'Slökkt er á innskráningu með :provider. Ef þú skráðir þig áður inn með :provider skaltu setja lykilorð fyrir aðganginn þinn — við sendum þér hlekk í tölvupósti.',
        'unavailable_set_password' => 'Setja lykilorð',
        'cancelled' => 'Hætt var við innskráningu með :provider. Reyndu aftur.',
        'failed' => 'Ekki tókst að skrá þig inn með :provider. Reyndu aftur.',
        'expired' => 'Innskráningin með :provider rann út áður en henni lauk. Byrjaðu aftur.',
        'email_missing' => 'Aðgangurinn þinn hjá :provider deildi ekki netfangi og því er ekki hægt að nota hann til innskráningar.',
        'email_taken' => 'Netfang þessa aðgangs hjá :provider tilheyrir öðrum aðgangi á :site. Skráðu þig inn á þann aðgang til að tengja :provider þar.',
        'link_expired' => 'Lotan til að tengja aðganginn rann út eða breyttist. Byrjaðu aftur að tengja aðganginn.',
        'already_signed_in' => 'Þú ert þegar með virka innskráningu. Til að geta líka skráð þig inn með :provider skaltu tengja það undir „Tengdir aðgangar“.',
        'already_linked' => 'Þessi aðgangur hjá :provider er nú þegar tengdur öðrum aðgangi.',
        'provider_already_linked' => 'Aðgangurinn þinn er nú þegar tengdur öðrum aðgangi hjá :provider.',
        'pending_link' => 'Það er nú þegar til aðgangur með þessu netfangi. Skráðu þig inn eins og áður — með lykilorðinu þínu eða öðrum samfélagsmiðlaaðgangi — og aðgangurinn þinn hjá :provider verður tengdur sjálfkrafa.',
        'password_removed' => 'Netfangið þitt er staðfest í gegnum :provider. Lykilorð sem hafði verið sett fyrir þetta netfang var fjarlægt — þú getur sett nýtt á prófílnum þínum.',
        'address_unconfirmed' => 'Staðfestu fyrst netfangið þitt og tengdu svo :provider.',
    ],
];
