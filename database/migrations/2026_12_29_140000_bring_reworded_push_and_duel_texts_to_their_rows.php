<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The pushes' texts as config/push_messages.php shipped them until now,
     * each beside the one it ships now: by kind, field and language,
     * [before => now]. English ("en") is the row's own column; the rest are
     * its translations. Written out here rather than read from the config,
     * which a later release changes again.
     */
    private const array PUSH = [
        'overtaken' => [
            'title' => [
                'en' => ['{rival} passed you on {board}' => '{rival} passed you on the “{board}” leaderboard'],
                'es' => ['{rival} le ha superado en «{board}»' => '{rival} le ha superado en la clasificación «{board}»'],
                'it' => ['{rival} ora la precede nella classifica «{board}»' => '{rival} la supera nella classifica «{board}»'],
                'ja' => ['{rival}が「{board}」であなたを追い抜きました' => '「{board}」ランキングで{rival}に追い抜かれました'],
                'hu' => ['{rival} megelőzte Önt. Ranglista: {board}' => '{rival} megelőzte Önt a ranglistán: „{board}”'],
                'sr' => ['{rival} је сада испред вас на ранг листи „{board}“' => '{rival} је сада испред вас на ранг-листи „{board}“'],
                'fi' => ['{rival} ohitti sinut listalla ”{board}”' => '{rival} ohitti sinut tulostaululla ”{board}”'],
                'zh' => ['{rival}在“{board}”榜上超过了您' => '{rival} 在“{board}”榜上超过了您'],
                'ka' => ['{rival}-მა გაგისწროთ რეიტინგში „{board}“' => '{rival} ახლა თქვენზე წინაა რეიტინგში „{board}“'],
                'fil' => ['Nalampasan ka ni {rival} sa “{board}”' => 'Nalampasan ka ni {rival} sa leaderboard na “{board}”'],
                'ms' => ['{rival} memintas anda di papan “{board}”' => '{rival} memintas anda di papan pendahulu “{board}”'],
                'hi' => ['{rival} ने “{board}” में आपको पीछे छोड़ दिया' => '{rival} ने “{board}” लीडरबोर्ड पर आपको पीछे छोड़ दिया'],
                'bn' => ['{rival} “{board}”-এ আপনাকে ছাড়িয়ে গেছে' => '{rival} “{board}” লিডারবোর্ডে আপনাকে ছাড়িয়ে গেছেন'],
                'id' => ['{rival} menyalip Anda di papan “{board}”' => '{rival} menyalip Anda di papan peringkat “{board}”'],
                'ar' => ['تجاوزك {rival} في لوحة «{board}»' => '{rival} أمامك الآن في لوحة الصدارة «{board}»'],
                'ur' => ['{rival} نے “{board}” میں آپ کو پیچھے چھوڑ دیا' => '{rival} نے لیڈر بورڈ “{board}” میں آپ کو پیچھے چھوڑ دیا'],
                'he' => ['{rival} כבר לפניך בטבלה ״{board}״' => '{rival} כבר לפניך בטבלה "{board}"'],
            ],
            'body' => [
                'en' => ['You’re #{place} now. Come back and take your place back.' => 'You’re #{place} now. Ready to take your place back?'],
                'de' => ['Sie sind jetzt auf Platz {place}. Holen Sie sich Ihren Platz zurück!' => 'Sie sind jetzt auf Platz {place}. Möchten Sie sich Ihren alten Platz zurückholen?'],
                'es' => ['Ahora está en el puesto {place}. Vuelva y recupere su lugar.' => 'Ahora usted está en el puesto {place}. ¿Se anima a recuperar su lugar?'],
                'fr' => ['Vous êtes maintenant {place}e. Revenez reprendre votre place.' => 'Vous êtes maintenant n° {place}. Envie de reprendre votre place ?'],
                'it' => ['Ora lei è al {place}° posto. Torni a riprendersi il suo.' => 'Ora è al posto numero {place}. Vuole riprendersi quello di prima?'],
                'pt' => ['Agora você está em {place}º lugar. Volte e recupere sua posição.' => 'Agora você está em {place}º lugar. Que tal recuperar sua posição?'],
                'tr' => ['Şu an {place}. sıradasınız. Gelin, yerinizi geri alın.' => 'Şu an {place}. sıradasınız. Yerinizi geri almaya hazır mısınız?'],
                'ro' => ['Acum sunteți pe locul {place}. Reveniți să vă luați locul înapoi.' => 'Acum sunteți pe locul {place}. Vreți să vă recuperați locul?'],
                'el' => ['Είστε πλέον στη θέση {place}. Ελάτε να κερδίσετε πίσω την προηγούμενη.' => 'Είστε πλέον στη θέση {place}. Θα πάρετε πίσω την προηγούμενη θέση σας;'],
                'nl' => ['U staat nu op plaats {place}. Kom terug en herover uw plaats.' => 'U staat nu op plaats {place}. Klaar om uw plek terug te pakken?'],
                'hu' => ['Jelenlegi helyezése: {place}. Szerezze vissza a korábbi helyét!' => 'Jelenlegi helyezése: {place}. Visszaszerzi a korábbi helyét?'],
                'cs' => ['Teď jste na {place}. místě. Vraťte se a získejte své místo zpět.' => 'Teď jste na {place}. místě. Vybojujete si zpět to původní?'],
                'sk' => ['Teraz ste na {place}. mieste. Vráťte sa a získajte svoje miesto späť.' => 'Teraz ste na {place}. mieste. Vybojujete si svoje miesto späť?'],
                'sr' => ['Сада сте на {place}. месту. Дођите и вратите своје место.' => 'Сада сте на {place}. месту. Хоћете ли да вратите претходно место?'],
                'hr' => ['Sada ste na {place}. mjestu. Dođite i vratite svoje mjesto.' => 'Sada ste na {place}. mjestu. Hoćete li ponovno osvojiti prijašnje mjesto?'],
                'sl' => ['Zdaj ste na {place}. mestu. Vrnite se in znova osvojite svoje mesto.' => 'Zdaj ste na {place}. mestu. Ali si boste priborili svoje mesto nazaj?'],
                'et' => ['Olete nüüd {place}. kohal. Tulge ja võtke oma koht tagasi.' => 'Olete nüüd {place}. kohal. Kas võtate oma koha tagasi?'],
                'zh' => ['您现在排第 {place} 名。回来夺回您的位置吧。' => '您现在排第 {place} 名。要夺回您的位置吗？'],
                'vi' => ['Bạn hiện đứng thứ {place}. Hãy giành lại vị trí cũ nhé!' => 'Bạn hiện đứng thứ {place}. Bạn có muốn giành lại vị trí cũ không?'],
                'ms' => ['Kini anda di tempat ke-{place}. Kembalilah dan rebut semula tempat anda.' => 'Kini anda di tempat ke-{place}. Sedia merebut semula kedudukan anda?'],
                'cnr' => ['Sada ste na {place}. mjestu. Dođite i vratite svoje mjesto.' => 'Sada ste na {place}. mjestu. Hoćete li da vratite prethodno mjesto?'],
                'bs' => ['Sada ste na {place}. mjestu. Dođite i vratite svoje mjesto.' => 'Sada ste na {place}. mjestu. Hoćete li vratiti prethodno mjesto?'],
                'sq' => ['Tani jeni në vendin {place}. Kthehuni dhe rimerrni vendin tuaj.' => 'Tani jeni në vendin {place}. A do ta rimerrni vendin e mëparshëm?'],
                'hi' => ['अब आप नंबर {place} पर हैं। आएँ और अपनी जगह वापस लें।' => 'अब आप नंबर {place} पर हैं। क्या आप अपना स्थान वापस लेने के लिए तैयार हैं?'],
                'bn' => ['আপনি এখন {place} নম্বরে। ফিরে এসে নিজের জায়গা ফিরিয়ে নিন।' => 'আপনি এখন {place} নম্বরে। নিজের জায়গা ফিরিয়ে নেবেন?'],
                'id' => ['Anda sekarang di posisi {place}. Kembali dan rebut lagi tempat Anda.' => 'Anda sekarang di posisi {place}. Siap merebut kembali tempat Anda?'],
                'ur' => ['آپ اب {place} نمبر پر ہیں۔ آئیں اور اپنی جگہ واپس لیں۔' => 'آپ اب {place} نمبر پر ہیں۔ اپنی پوزیشن واپس لینے کے لیے تیار ہیں؟'],
                'he' => ['ירדת למקום {place}. אפשר לחזור ולקחת בחזרה את המקום שלך.' => 'ירדת למקום {place}. רוצה לקחת בחזרה את המקום שלך?'],
            ],
        ],
        'new_duel' => [
            'title' => [
                'ru' => ['Новая дуэль в {game}' => 'Новая дуэль в игре «{game}»'],
                'bg' => ['Нов дуел в {game}' => 'Нов дуел в играта „{game}“'],
                'de' => ['Ein neues Duell in {game}' => 'Neues Duell im Spiel „{game}“'],
                'es' => ['Un nuevo duelo en {game}' => 'Nuevo duelo en el juego «{game}»'],
                'fr' => ['Un nouveau duel dans {game}' => 'Nouveau duel dans le jeu « {game} »'],
                'it' => ['Un nuovo duello in {game}' => 'Nuovo duello nel gioco «{game}»'],
                'pt' => ['Um novo duelo em {game}' => 'Novo duelo no jogo “{game}”'],
                'tr' => ['{game} oyununda yeni bir düello' => '“{game}” oyununda yeni bir düello'],
                'ja' => ['{game}で新しいデュエル' => 'ゲーム「{game}」で新しいデュエル'],
                'pl' => ['Nowy pojedynek w {game}' => 'Nowy pojedynek w grze „{game}”'],
                'ro' => ['Un duel nou în {game}' => 'Un duel nou în jocul „{game}”'],
                'el' => ['Νέα μονομαχία στο {game}' => 'Νέα μονομαχία στο παιχνίδι «{game}»'],
                'nl' => ['Een nieuw duel in {game}' => 'Een nieuw duel in het spel “{game}”'],
                'hu' => ['Új párbaj: {game}' => 'Új párbaj: „{game}”'],
                'cs' => ['Nový duel ve hře {game}' => 'Nový duel ve hře „{game}“'],
                'sk' => ['Nový duel v hre {game}' => 'Nový duel v hre „{game}“'],
                'sr' => ['Нови дуел у игри {game}' => 'Нови дуел у игри „{game}“'],
                'hr' => ['Novi dvoboj u igri {game}' => 'Novi dvoboj u igri „{game}“'],
                'sl' => ['Nov dvoboj v igri {game}' => 'Nov dvoboj v igri „{game}“'],
                'fi' => ['Uusi kaksintaistelu pelissä {game}' => 'Uusi kaksintaistelu pelissä ”{game}”'],
                'sv' => ['En ny duell i {game}' => 'En ny duell i spelet ”{game}”'],
                'nb' => ['En ny duell i {game}' => 'En ny duell i spillet «{game}»'],
                'da' => ['En ny duel i {game}' => 'En ny duel i spillet „{game}“'],
                'et' => ['Uus duell mängus {game}' => 'Uus duell mängus „{game}“'],
                'lt' => ['Nauja dvikova žaidime {game}' => 'Nauja dvikova žaidime „{game}“'],
                'lv' => ['Jauns duelis spēlē {game}' => 'Jauns duelis spēlē „{game}”'],
                'uk' => ['Нова дуель у {game}' => 'Нова дуель у грі «{game}»'],
                'zh' => ['{game}里有一场新对决' => '游戏“{game}”里有一场新对决'],
                'ka' => ['ახალი დუელი {game}-ში' => 'ახალი დუელი თამაშში „{game}“'],
                'is' => ['Nýtt einvígi í {game}' => 'Nýtt einvígi í leiknum „{game}“'],
                'th' => ['มีดวลใหม่ใน {game}' => 'มีดวลใหม่ในเกม “{game}”'],
                'vi' => ['Trận đấu tay đôi mới trong {game}' => 'Trận đấu tay đôi mới trong trò chơi “{game}”'],
                'fil' => ['May bagong duel sa {game}' => 'May bagong duel sa larong “{game}”'],
                'ms' => ['Duel baharu dalam {game}' => 'Duel baharu dalam permainan “{game}”'],
                'cnr' => ['Novi duel u igri {game}' => 'Novi duel u igri „{game}“'],
                'bs' => ['Novi duel u igri {game}' => 'Novi duel u igri „{game}“'],
                'mk' => ['Нов дуел во {game}' => 'Нов дуел во играта „{game}“'],
                'sq' => ['Një duel i ri në {game}' => 'Një duel i ri në lojën „{game}“'],
                'hi' => ['{game} में नया मुकाबला' => '“{game}” गेम में नया मुकाबला'],
                'bn' => ['{game}-এ নতুন ডুয়েল' => '“{game}” গেমে নতুন ডুয়েল'],
                'id' => ['Duel baru di {game}' => 'Duel baru di game “{game}”'],
                'ar' => ['مبارزة جديدة في {game}' => 'مبارزة جديدة في لعبة «{game}»'],
                'ur' => ['{game} میں نیا مقابلہ' => 'گیم “{game}” میں نیا مقابلہ'],
                'he' => ['דו־קרב חדש ב־{game}' => 'דו־קרב חדש במשחק "{game}"'],
            ],
            'body' => [
                'de' => ['{rival} wartet mit neuen Beiträgen. Schaffen Sie es bis zum Boss?' => '{rival} wartet mit neuen Beiträgen auf Sie. Schaffen Sie es bis zum Boss?'],
                'es' => ['{rival} le espera con nuevas publicaciones. ¿Llegará hasta el jefe final?' => '{rival} le espera con nuevas publicaciones. ¿Llegará usted hasta el jefe final?'],
                'el' => ['{rival} σας περιμένει με νέες αναρτήσεις. Θα φτάσετε μέχρι το boss;' => '{rival} σας περιμένει με νέες αναρτήσεις. Θα φτάσετε μέχρι το τελικό αφεντικό;'],
                'nl' => ['{rival} wacht met nieuwe berichten. Haalt u de eindbaas?' => '{rival} wacht op u met nieuwe berichten. Haalt u de eindbaas?'],
                'hu' => ['{rival} új bejegyzésekkel várja. Eljut a bossig?' => '{rival} új bejegyzésekkel várja Önt. Eljut Ön a főellenfélig?'],
                'cs' => ['{rival} čeká s novými příspěvky. Dostanete se až k bossovi?' => '{rival} na vás čeká s novými příspěvky. Dostanete se až k bossovi?'],
                'fi' => ['{rival} odottaa uusien julkaisujen kanssa. Pääsetkö loppubossille asti?' => '{rival} odottaa sinua, ja tarjolla on uusia julkaisuja. Pääsetkö pomolle asti?'],
                'sv' => ['{rival} väntar med nya inlägg. Klarar du dig till bossen?' => '{rival} väntar på dig med nya inlägg. Kan du ta dig ända till bossen?'],
                'nb' => ['{rival} venter med nye innlegg. Klarer du å nå bossen?' => '{rival} venter på deg med nye innlegg. Klarer du å nå bossen?'],
                'da' => ['{rival} venter med nye opslag. Kan du nå helt frem til bossen?' => '{rival} venter på dig med nye opslag. Kan du nå helt frem til bossen?'],
                'zh' => ['{rival}带着新帖子等您。您能一路打到 Boss 吗？' => '{rival} 带着新帖子等您。您能一路打到 Boss 吗？'],
                'is' => ['{rival} bíður með nýjar færslur. Nærðu alla leið að lokabossanum?' => '{rival} bíður þín ásamt nýjum færslum. Nærðu alla leið að lokaandstæðingnum?'],
                'th' => ['{rival} รออยู่กับโพสต์ใหม่ ๆ ไปถึงบอสได้ไหม?' => '{rival} รอดวลกับคุณพร้อมโพสต์ใหม่ ๆ คุณจะไปถึงบอสได้ไหม?'],
                'vi' => ['{rival} đang chờ với bài đăng mới. Bạn có đấu được đến trùm không?' => 'Có bài đăng mới và {rival} đang chờ bạn. Bạn có đi được đến trùm cuối không?'],
                'fil' => ['Naghihintay si {rival} kasama ang mga bagong post. Kaya mo bang makarating sa boss?' => 'Naghihintay sa iyo si {rival}, may dalang mga bagong post. Kaya mo bang umabot hanggang sa huling kalaban, ang boss?'],
                'ms' => ['{rival} menunggu dengan siaran baharu. Bolehkah anda sampai ke bos?' => '{rival} menanti anda dengan siaran baharu. Bolehkah anda sampai ke bos?'],
                'ar' => ['{rival} ينتظرك بمنشورات جديدة. هل تصل إلى الزعيم؟' => '{rival} بانتظارك مع منشورات جديدة. هل يمكنك الوصول إلى الزعيم؟'],
                'ur' => ['{rival} نئی پوسٹس کے ساتھ آپ کا منتظر ہے۔ کیا آپ باس تک پہنچ پائیں گے؟' => '{rival} کو نئی پوسٹس کے ساتھ آپ کا انتظار ہے۔ کیا آپ باس تک پہنچ پائیں گے؟'],
            ],
        ],
        'rematch' => [
            'title' => [
                'ru' => ['{rival} ждёт реванша' => '{rival} ждёт вас на реванш'],
                'de' => ['{rival} wartet auf eine Revanche' => '{rival} erwartet Sie zur Revanche'],
                'pt' => ['{rival} está esperando uma revanche' => '{rival} está esperando você para uma revanche'],
                'pl' => ['{rival} czeka na rewanż' => '{rival} zaprasza Cię na rewanż'],
                'nl' => ['{rival} wacht op revanche' => '{rival} wacht op uw revanche'],
                'hu' => ['{rival} várja a visszavágót' => '{rival} várja Önt egy visszavágóra'],
                'cs' => ['{rival} čeká na odvetu' => '{rival} čeká na vaši odvetu'],
                'sk' => ['{rival} čaká na odvetu' => '{rival} vás čaká na odvetu'],
                'hr' => ['{rival} čeka revanš' => '{rival} vas čeka na revanšu'],
                'sl' => ['{rival} čaka na revanšo' => '{rival} vas vabi na revanšo'],
                'et' => ['{rival} ootab kordusmatši' => '{rival} ootab teid kordusmatšile'],
                'lt' => ['{rival} laukia revanšo' => '{rival} kviečia jus į revanšą'],
                'lv' => ['{rival} gaida revanšu' => '{rival} gaida jūs uz revanšu'],
                'uk' => ['{rival} чекає на реванш' => '{rival} чекає вас на реванш'],
                'zh' => ['{rival}在等您再战' => '{rival} 在等您再战'],
                'th' => ['{rival} รอให้ดวลแก้มืออยู่' => '{rival} รอคุณมาดวลแก้มือ'],
                'vi' => ['{rival} đang chờ tái đấu' => '{rival} đang chờ bạn tái đấu'],
                'fil' => ['Naghihintay si {rival} ng rematch' => 'Hinihintay ka ni {rival} para sa rematch'],
                'ms' => ['{rival} menunggu untuk perlawanan semula' => '{rival} menunggu anda untuk perlawanan semula'],
                'bs' => ['{rival} čeka revanš' => '{rival} vas čeka na revanš'],
                'id' => ['{rival} menunggu tanding ulang' => '{rival} menunggu Anda untuk tanding ulang'],
                'ar' => ['{rival} ينتظر مبارزة الإعادة' => '{rival} بانتظارك لمبارزة إعادة'],
                'ur' => ['{rival} ری میچ کے لیے آپ کا منتظر ہے' => '{rival} کو ری میچ کے لیے آپ کا انتظار ہے'],
                'he' => ['{rival} מחכה למשחק חוזר' => '{rival} מחכה לך למשחק חוזר'],
            ],
            'body' => [
                'it' => ['L’ultima volta è finita {score}. Ci riprova con nuovi post?' => 'L’ultima volta è finita {score}. Un altro tentativo con nuovi post?'],
                'ka' => ['ბოლოს შედეგი {score} იყო. კიდევ სცდით ახალი პოსტებით?' => 'წინა ჯერზე შედეგი {score} იყო. კიდევ სცდით ახალი პოსტებით?'],
                'vi' => ['Lần trước là {score}. Thử lại với bài đăng mới nhé?' => 'Lần trước là {score}. Bạn có muốn thử lại với bài đăng mới không?'],
                'fil' => ['Noong huli, {score} ang nakuha mo. Isa pang try sa mga bagong post?' => 'Noong huling laban, {score} ang iskor. Isa pang subok sa mga bagong post?'],
                'ms' => ['Kali lepas, skornya {score}. Cuba sekali lagi dengan siaran baharu?' => 'Skor kali lepas ialah {score}. Cuba sekali lagi dengan siaran baharu?'],
                'cnr' => ['Prošli put bilo je {score}. Još jedan pokušaj s novim objavama?' => 'Prošli put je bilo {score}. Još jedan pokušaj s novim objavama?'],
                'bs' => ['Prošli put rezultat je bio {score}. Još jedan pokušaj uz nove objave?' => 'Prošli put je rezultat bio {score}. Još jedan pokušaj s novim objavama?'],
                'id' => ['Terakhir skornya {score}. Mau coba lagi dengan postingan baru?' => 'Terakhir kali skornya {score}. Ingin mencoba lagi dengan postingan baru?'],
            ],
        ],
        'votes_waiting' => [
            'title' => [
                'de' => ['Ihre Stimmen zählen noch nicht' => 'Ihre Stimmen wurden noch nicht gezählt'],
                'el' => ['Οι ψήφοι σας δεν έχουν μετρήσει ακόμα' => 'Οι ψήφοι σας δεν έχουν μετρηθεί ακόμη'],
                'hu' => ['A szavazatai még nem számítanak bele' => 'A szavazatait még nem számítottuk be'],
                'mk' => ['Вашите гласови сè уште не се засметани' => 'Вашите гласови сѐ уште не се засметани'],
            ],
            'body' => [
                'fr' => ['Connectez-vous ou confirmez votre adresse e-mail pour les valider.' => 'Connectez-vous ou confirmez votre adresse e-mail pour que nous les prenions en compte.'],
                'el' => ['Συνδεθείτε ή επιβεβαιώστε το email σας για να μετρήσουν.' => 'Συνδεθείτε ή επιβεβαιώστε τη διεύθυνση email σας για να τις μετρήσουμε.'],
                'da' => ['Log ind, eller bekræft din e-mail, så de kan tælle med.' => 'Log ind eller bekræft din e-mail, så tæller vi dine stemmer med.'],
                'ms' => ['Log masuk atau sahkan e-mel anda supaya kami dapat mengiranya.' => 'Log masuk atau sahkan e-mel anda supaya undian anda dikira.'],
            ],
        ],
        'come_back' => [
            'title' => [
                'fil' => ['May mga bagong post para sa\'yo' => 'May mga bagong post para sa iyo'],
            ],
            'body' => [
                'es' => ['Desde su última visita hay duelos y publicaciones nuevas. Venga a votar.' => 'Desde su última visita hay nuevos duelos y publicaciones. Venga a votar.'],
                'th' => ['มีดวลและโพสต์ใหม่ ๆ ตั้งแต่ครั้งล่าสุดที่คุณมา แวะมาโหวตสิ' => 'มีดวลและโพสต์ใหม่ ๆ ตั้งแต่ครั้งล่าสุดที่คุณมา แวะมาโหวตกันเลย'],
                'fil' => ['May mga bagong duel at post mula noong huli kang bumisita. Halika\'t bumoto.' => 'May mga bagong duel at post mula noong huli kang bumisita. Halika’t bumoto.'],
                'ms' => ['Ada duel dan siaran baharu sejak lawatan terakhir anda. Mari mengundi.' => 'Ada duel dan siaran baharu sejak kali terakhir anda ke sini. Singgahlah untuk mengundi.'],
                'cnr' => ['Novi dueli i objave od vaše posljednje posjete. Dođite i glasajte.' => 'Od vaše posljednje posjete stigli su novi dueli i objave. Dođite i glasajte.'],
                'mk' => ['Има нови дуели и објави од вашата последна посета. Дојдете и гласајте.' => 'По вашата последна посета се појавија нови дуели и објави. Дојдете и гласајте.'],
            ],
        ],
        'top_of_day' => [
            'title' => [
                'tr' => ['Günün en iyi 5\'i' => 'Günün en iyi 5’i'],
                'el' => ['Οι 5 κορυφαίες της ημέρας' => 'Οι 5 κορυφαίες αναρτήσεις της ημέρας'],
                'sr' => ['Топ 5 дана' => 'Топ 5 данас'],
                'cnr' => ['Top 5 dana' => 'Top 5 danas'],
                'bs' => ['Top 5 dana' => 'Top 5 danas'],
                'bn' => ['আজকের সেরা ৫' => 'আজকের সেরা 5'],
            ],
            'body' => [
                'da' => ['De opslag, flest har stemt på i dag.' => 'De opslag, der har fået flest stemmer i dag.'],
                'fil' => ['Mga post na pinakamaraming binoto ngayong araw.' => 'Mga post na pinakamaraming boto ang natanggap ngayong araw.'],
                'ur' => ['آج جن پوسٹس کو سب سے زیادہ ووٹ ملے۔' => 'وہ پوسٹس جنہیں آج سب سے زیادہ ووٹ ملے۔'],
            ],
        ],
    ];

    /**
     * A Duel step's texts in the site's own words until now (games.duel.*),
     * each beside the words it has now, in the form a step stores them
     * (DuelDefaultTexts): :rival, :target and :count as {rival}, {target} and
     * {count}, and a line with plural forms in the form its language gives
     * three. By text key, then language, [before => now]. A text reworded and
     * then reworded again, to address the reader as the site does, has both
     * its earlier lines here, each to the last. A line whose form for three
     * stayed the same is not here: a step holding it still reads as the
     * site's own words.
     */
    private const array DUEL = [
        'challenge_title' => [
            'ja' => ['{rival} に挑戦' => '{rival} に勝ちましょう'],
            'ro' => ['Învingeți-l pe {rival}' => 'Câștigați duelul cu {rival}'],
            'hr' => ['Pobijedite {rival}' => 'Pobijedite suparnika: {rival}'],
            'lt' => ['Įveikite {rival}' => 'Įveikite varžovą {rival}'],
            'lv' => ['Uzvariet {rival}' => 'Uzvariet pretinieku {rival}'],
            'is' => ['Sigraðu {rival}' => 'Sigraðu andstæðinginn {rival}'],
            'cnr' => ['Pobijedite {rival}' => 'Pobijedite protivnika {rival}'],
            'bs' => ['Pobijedite {rival}' => 'Pobijedite protivnika: {rival}'],
            'mk' => ['Победете го {rival}' => 'Победете го противникот {rival}'],
            'sq' => ['Mundeni {rival}' => 'Mundni rivalin {rival}'],
        ],
        'challenge_text' => [
            'bg' => ['Нов набор двойки. Съвпаднете с публиката поне {target} пъти: равенството е във ваша полза.' => 'Нов набор от двойки. Изберете същото като публиката поне {target} пъти: равенството е във ваша полза.'],
            'de' => ['Neue Paare. Treffen Sie mindestens {target}-mal die Wahl der Community: Ein Unentschieden zählt für Sie.' => 'Neue Paare. Wählen Sie mindestens {target}-mal dasselbe wie die Mehrheit. Ein Unentschieden zählt für Sie.'],
            'es' => ['Nueva tanda de pares. Coincida con el público {target} veces o más: el empate cuenta a su favor.' => 'Nueva tanda de pares. Elija lo mismo que la mayoría al menos {target} veces. En caso de empate, gana usted.'],
            'fr' => ['Une nouvelle série de paires. Faites le même choix que le public au moins {target} fois : en cas d’égalité, vous gagnez.' => 'Une nouvelle série de paires. Faites le même choix que le public au moins {target} fois : en cas d’égalité, vous gagnez.'],
            'it' => ['Una nuova serie di coppie. Faccia la stessa scelta del pubblico almeno {target} volte: il pareggio conta a suo favore.' => 'Una nuova serie di confronti. Faccia la stessa scelta del pubblico almeno {target} volte: basta pareggiare per vincere.'],
            'pt' => ['Um novo conjunto de pares. Coincida com a maioria pelo menos {target} vezes: o empate conta a seu favor.' => 'Um novo conjunto de pares. Escolha o mesmo que a maioria pelo menos {target} vezes: o empate conta a seu favor.'],
            'tr' => ['Yeni bir çift seti. En az {target} kez toplulukla aynı seçimi yapın: beraberlik sizin lehinize sayılır.' => 'Yeni fotoğraf çiftleri. En az {target} kez toplulukla aynı seçimi yapın: beraberlik sizin lehinize sayılır.'],
            'ja' => ['新しいペアのセットです。{target} 回以上みんなと同じ選択をしましょう。引き分けはあなたの勝ちです。' => '新しい画像の組み合わせです。{target} 回以上みんなと同じ選択をしましょう。引き分けはあなたの勝ちです。'],
            'pl' => ['Nowy zestaw par. Wybierz jak większość co najmniej {target} razy: remis liczy się na Twoją korzyść.' => 'Nowy zestaw par. Traf w wybór większości co najmniej {target} razy: remis liczy się na Twoją korzyść.'],
            'el' => ['Νέο σετ ζευγαριών. Συμφωνήστε με το κοινό τουλάχιστον {target} φορές: η ισοπαλία μετράει υπέρ σας.' => 'Νέα ζευγάρια εικόνων. Συμφωνήστε με το κοινό τουλάχιστον {target} φορές: η ισοπαλία μετράει υπέρ σας.'],
            'nl' => ['Een nieuwe set paren. Kies minstens {target} keer hetzelfde als de meerderheid: gelijkspel telt voor u.' => 'Een nieuwe set paren. Kies minstens {target} keer hetzelfde als de meerderheid: een gelijkspel telt in uw voordeel.'],
            'hu' => ['Új pársorozat. Találja el a közönség választását legalább {target} alkalommal: döntetlennél Ön nyer.' => 'Új képpárok. Találja el a közönség választását legalább {target} alkalommal: döntetlennél Ön nyer.'],
            'sr' => ['Нови сет парова. Изаберите као публика бар {target} пута: нерешено се рачуна у вашу корист.' => 'Нови парови слика. Бар {target} пута изаберите исто што и публика: нерешено се рачуна у вашу корист.'],
            'sl' => ['Nov nabor parov. Izberite kot večina v vsaj {target} parih: izenačenje šteje za vas.' => 'Nov nabor parov. Izberite kot večina vsaj v {target} parih: izenačenje šteje za vas.'],
            'sv' => ['En ny uppsättning par. Välj som publiken minst {target} gånger: oavgjort räknas till din fördel.' => 'En ny uppsättning par. Välj samma som majoriteten minst {target} gånger: oavgjort räknas till din fördel.'],
            'uk' => ['Новий набір пар. Оберіть як більшість щонайменше {target} рази: нічия на вашу користь.' => 'Новий набір пар. Оберіть те саме, що й більшість, щонайменше {target} рази. Нічия — на вашу користь.'],
            'zh' => ['新一轮题组。至少 {target} 次与大众一致即可，平局算您赢。' => '这场对决用新的几组照片。至少 {target} 次与大多数人的选择一致即可，平局算您赢。'],
            'ka' => ['წყვილების ახალი ნაკრები. დაემთხვიეთ საზოგადოებას მინიმუმ {target}-ჯერ: ფრე თქვენს სასარგებლოდ ითვლება.' => 'სურათების ახალი წყვილები. აირჩიეთ ის, რასაც უმრავლესობა ირჩევს — საჭიროა მინიმუმ {target} დამთხვევა. ფრე თქვენს სასარგებლოდ ითვლება.'],
            'vi' => ['Một bộ cặp mới. Chọn giống số đông ít nhất {target} lần: hòa thì tính bạn thắng.' => 'Các cặp ảnh mới. Chọn giống số đông ít nhất {target} lần: hòa thì tính bạn thắng.'],
            'ms' => ['Set pasangan baharu. Pilih sama seperti ramai sekurang-kurangnya {target} kali: seri dikira memihak kepada anda.' => 'Set pasangan gambar baharu. Buat pilihan yang sama dengan kebanyakan orang sekurang-kurangnya {target} kali: seri dikira memihak kepada anda.'],
            'cnr' => ['Novi set parova. Složite se sa publikom bar {target} puta: neriješeno ide vama u korist.' => 'Novi parovi. Složite se s većinom bar {target} puta: neriješeno ide vama u korist.'],
            'bs' => ['Novi set parova. Složite se s publikom barem {target} puta: neriješeno ide vama u korist.' => 'Novi parovi slika. Složite se s većinom barem {target} puta: neriješeno ide vama u korist.'],
            'sq' => ['Një grup i ri çiftesh. Zgjidhni si shumica të paktën {target} herë: barazimi llogaritet për ju.' => 'Çifte fotosh të reja. Zgjidhni si shumica të paktën {target} herë: barazimi llogaritet për ju.'],
            'hi' => ['जोड़ियों का नया सेट। कम से कम {target} बार सबकी पसंद चुनें: बराबरी पर जीत आपकी होगी।' => 'इस मुकाबले में नई तस्वीरें होंगी। कम से कम {target} बार सबकी पसंद चुनें: बराबरी पर जीत आपकी होगी।'],
            'bn' => ['নতুন এক সেট জোড়া। অন্তত {target} বার সবার পছন্দের সাথে মেলান: টাই হলেও জয় আপনার।' => 'নতুন ছবির জোড়া। বেশিরভাগ মানুষ যা বেছে নিয়েছেন, অন্তত {target} বার তা-ই বেছে নিন। টাই হলে জয় আপনার।'],
            'id' => ['Set pasangan baru. Pilih sama dengan mayoritas minimal {target} kali: hasil seri dihitung untuk Anda.' => 'Pasangan gambar baru. Pilih yang sama dengan mayoritas minimal {target} kali. Hasil seri menguntungkan Anda.'],
            'ur' => ['جوڑیوں کا نیا سیٹ۔ کم از کم {target} بار اکثریت والی پسند چنیں: برابری آپ کے حق میں گنی جاتی ہے۔' => 'اس مقابلے میں نئی تصویریں ہوں گی۔ کم از کم {target} بار اکثریت کی پسند چنیں: برابری آپ کے حق میں گنی جاتی ہے۔'],
            'he' => ['סט חדש של זוגות. הסכימו עם הקהל {target} פעמים או יותר: תיקו נחשב לטובתך.' => 'צמדים חדשים. המטרה: לבחור כמו הקהל לפחות {target} פעמים. תיקו נחשב לטובתך.'],
        ],
        'challenge_button' => [
            'ro' => ['Acceptă provocarea' => 'Acceptați provocarea'],
            'hu' => ['Elfogadom a kihívást' => 'Kihívás elfogadása'],
            'ar' => ['اقبل التحدي' => 'قبول التحدي'],
            'ur' => ['چیلنج قبول کریں' => 'مقابلہ قبول کریں'],
        ],
        'ladder_title' => [
            'fil' => ['Talunin ang {count} kalaban nang sunud-sunod' => 'Talunin ang {count} kalaban nang sunod-sunod'],
        ],
        'next_button' => [
            'bg' => ['Следващ: {rival}' => 'Следва: {rival}'],
            'fr' => ['Suivant : {rival}' => 'Suivant : {rival}'],
            'it' => ['Prossimo: {rival}' => 'Avanti: {rival}'],
            'pt' => ['Próximo: {rival}' => 'A seguir: {rival}'],
            'ja' => ['次の相手: {rival}' => '次のライバル：{rival}'],
            'ro' => ['Următorul: {rival}' => 'Mai departe: {rival}'],
            'el' => ['Επόμενος: {rival}' => 'Επόμενη μονομαχία: {rival}'],
            'sr' => ['Следећи: {rival}' => 'Даље: {rival}'],
            'hr' => ['Sljedeći: {rival}' => 'Dalje: {rival}'],
            'cnr' => ['Sljedeći: {rival}' => 'Dalje: {rival}'],
            'bs' => ['Sljedeći: {rival}' => 'Dalje: {rival}'],
            'sq' => ['Tjetri: {rival}' => 'Në radhë: {rival}'],
            'ur' => ['اگلا: {rival}' => 'اگلا مقابلہ: {rival}'],
            'he' => ['הבא: {rival}' => 'הקרב הבא: {rival}'],
        ],
        'lose_title' => [
            'de' => ['Knapp!' => 'Knapp verpasst!'],
            'tr' => ['Az kaldı!' => 'Çok yaklaştınız!'],
            'hr' => ['Za dlaku!' => 'Zamalo!'],
            'ar' => ['كدت تفعلها!' => 'كدت تفوز!'],
        ],
        'rematch_button' => [
            'en' => ['Rematch on a new set' => 'Rematch with new pairs'],
            'bg' => ['Реванш с нов набор' => 'Реванш с нови двойки'],
            'es' => ['Revancha con una nueva tanda' => 'Revancha con nuevos pares'],
            'fr' => ['Revanche sur une nouvelle série' => 'Revanche avec de nouvelles paires'],
            'it' => ['Rivincita su una nuova serie' => 'Rivincita con nuovi confronti'],
            'tr' => ['Yeni sette rövanş' => 'Yeni fotoğraf çiftleriyle rövanş'],
            'ja' => ['新しいセットで再戦' => '新しい組み合わせで再戦'],
            'el' => ['Ρεβάνς με νέο σετ' => 'Ρεβάνς με νέα ζευγάρια εικόνων'],
            'nl' => ['Revanche met nieuwe paren' => 'Revanche met nieuwe fotoparen'],
            'cs' => ['Odveta s novou sadou' => 'Odveta s novými dvojicemi'],
            'sk' => ['Odveta na novej sade' => 'Odveta s novými dvojicami'],
            'sr' => ['Реванш на новом сету' => 'Реванш са новим паровима слика'],
            'hr' => ['Revanš na novom nizu' => 'Revanš s novim parovima'],
            'sl' => ['Revanša na novem naboru' => 'Revanša z novimi pari'],
            'sv' => ['Returmatch på nya par' => 'Returmatch med nya par'],
            'da' => ['Omkamp med et nyt sæt' => 'Omkamp med nye par'],
            'lt' => ['Revanšas su naujomis poromis' => 'Žaisti revanšą su naujomis poromis'],
            'uk' => ['Реванш на новому наборі' => 'Реванш із новими парами'],
            'zh' => ['换一组题再战' => '用新的几组照片再战'],
            'vi' => ['Tái đấu với bộ mới' => 'Tái đấu bằng các cặp ảnh mới'],
            'fil' => ['Rematch sa bagong set' => 'Rematch sa mga bagong pares'],
            'ms' => ['Lawan semula dengan set baharu' => 'Lawan semula: set pasangan gambar baharu'],
            'cnr' => ['Revanš na novom setu' => 'Revanš s novim parovima'],
            'bs' => ['Revanš na novom setu' => 'Revanš s novim parovima slika'],
            'sq' => ['Revansh me një grup të ri' => 'Revansh me çifte fotosh të reja'],
            'hi' => [
                'नए सेट पर रीमैच' => 'नई तस्वीरों के साथ रीमैच खेलें',
                'नई तस्वीरों के साथ रीमैच' => 'नई तस्वीरों के साथ रीमैच खेलें',
            ],
            'bn' => [
                'নতুন সেটে রিম্যাচ' => 'নতুন ছবির জোড়া নিয়ে রিম্যাচ খেলুন',
                'নতুন ছবির জোড়া নিয়ে রিম্যাচ' => 'নতুন ছবির জোড়া নিয়ে রিম্যাচ খেলুন',
            ],
            'id' => ['Tanding ulang dengan set baru' => 'Tanding ulang dengan pasangan gambar baru'],
            'ar' => ['أعد النزال بمواجهات جديدة' => 'إعادة النزال بمواجهات جديدة'],
            'ur' => [
                'نئے سیٹ پر ری میچ' => 'نئی تصویروں کے ساتھ ری میچ کھیلیں',
                'نئی تصویروں کے ساتھ ری میچ' => 'نئی تصویروں کے ساتھ ری میچ کھیلیں',
            ],
            'he' => ['משחק חוזר על סט חדש' => 'משחק חוזר עם צמדים חדשים'],
        ],
        'save_text' => [
            'it' => ['Senza un account, le sue vittorie vanno perse quando esce.' => 'Senza un account, le sue vittorie vanno perse quando se ne va.'],
            'pl' => ['Bez konta Twoje wygrane przepadną, gdy wyjdziesz.' => 'Bez konta Twoje zwycięstwa przepadną, gdy wyjdziesz.'],
            'cs' => ['Bez účtu o své výhry přijdete, jakmile odejdete.' => 'Bez účtu o svá vítězství přijdete, jakmile odejdete.'],
            'sk' => ['Bez účtu sa vaše výhry po odchode stratia.' => 'Bez účtu sa vaše víťazstvá po odchode stratia.'],
        ],
        'gate_title' => [
            'en' => ['Save your run before {rival}' => 'Save your progress before you face {rival}'],
            'bg' => ['Запазете серията си преди двубоя срещу {rival}' => 'Запазете напредъка си преди двубоя срещу {rival}'],
            'fr' => ['Sauvegardez votre parcours avant d’affronter {rival}' => 'Sauvegardez votre progression avant d’affronter {rival}'],
            'el' => ['Αποθηκεύστε την πρόοδό σας πριν παίξετε εναντίον {rival}' => 'Αποθηκεύστε την πρόοδό σας πριν αντιμετωπίσετε τον αντίπαλο {rival}'],
            'sv' => ['Spara din runda före matchen mot {rival}' => 'Spara dina framsteg innan du möter {rival}'],
            'lt' => ['Išsaugokite pažangą prieš dvikovą su {rival}' => 'Išsaugokite pažangą prieš kovą su varžovu {rival}'],
            'lv' => ['Saglabājiet progresu pirms spēles pret {rival}' => 'Saglabājiet progresu pirms cīņas ar pretinieku {rival}'],
            'is' => ['Vistaðu framvinduna áður en þú mætir {rival}' => 'Vistaðu framvinduna áður en þú mætir andstæðingnum {rival}'],
            'th' => ['บันทึกความคืบหน้าก่อนเจอ {rival}' => 'บันทึกความคืบหน้าก่อนดวลกับ {rival}'],
            'sq' => ['Ruajeni progresin para duelit me {rival}' => 'Ruajeni progresin para duelit me rivalin {rival}'],
            'hi' => ['{rival} से खेलने से पहले अपनी प्रगति सेव करें' => '{rival} से मुकाबले से पहले अपनी प्रगति सेव करें'],
            'ur' => ['{rival} سے کھیلنے سے پہلے اپنی پیش رفت محفوظ کریں' => '{rival} کے خلاف کھیلنے سے پہلے اپنی پیش رفت محفوظ کریں'],
        ],
        'gate_text' => [
            'pl' => ['Bez konta Twoje wygrane nie zostaną zapisane.' => 'Bez konta Twoje zwycięstwa nie zostaną zapisane.'],
            'cs' => ['Bez účtu se vaše výhry neuloží.' => 'Bez účtu se vaše vítězství neuloží.'],
            'sk' => ['Bez účtu sa vaše výhry neuložia.' => 'Bez účtu sa vaše víťazstvá neuložia.'],
        ],
        'champion_title' => [
            'el' => ['Νικήσατε το boss!' => 'Νικήσατε το τελικό αφεντικό!'],
            'hu' => ['Legyőzte a bosst!' => 'Legyőzte a főellenfelet!'],
            'is' => ['Þú sigraðir endakallinn!' => 'Þú sigraðir lokaandstæðinginn!'],
        ],
        'champion_text' => [
            'tr' => ['Art arda {count} rakip yendiniz.' => 'Art arda yendiğiniz rakipler: {count} / {count}.'],
            'ja' => ['{count} 人のライバルに連続で勝ちました。' => '{count} 人のライバル全員に連勝しました。'],
            'hu' => ['Mind a(z) {count} ellenfelet legyőzte egymás után.' => 'Legyőzött {count} ellenfelet egymás után – az összeset.'],
            'zh' => ['您已连续击败全部 {count} 位对手。' => '您已连续击败 {count} 位对手。'],
            'ka' => ['თქვენ ზედიზედ დაამარცხეთ {count} მეტოქე.' => 'თქვენ ზედიზედ დაამარცხეთ ყველა მეტოქე — სულ {count}.'],
            'vi' => ['Bạn đã đánh bại liên tiếp cả {count} đối thủ.' => 'Bạn đã liên tiếp đánh bại {count} đối thủ.'],
            'fil' => ['Tinalo mo ang lahat ng {count} kalaban nang sunud-sunod.' => 'Tinalo mo ang lahat ng {count} kalaban nang sunod-sunod.'],
            'cnr' => ['Sva {count} protivnika pobijeđena su zaredom.' => 'Pobijedili ste sva {count} protivnika zaredom.'],
            'bs' => ['Sva {count} protivnika pobijeđena su zaredom.' => 'Pobijedili ste sva {count} protivnika zaredom.'],
            'id' => ['Anda mengalahkan {count} lawan berturut-turut.' => 'Anda mengalahkan semua {count} lawan berturut-turut.'],
        ],
    ];

    /**
     * The site's texts were reworded in every language. A text still as it
     * was shipped, or still in the site's words, becomes the new one; one the
     * project wrote — in English or in a language — stays, and so does a
     * language it removed.
     *
     * - The pushes (docs/architecture/push.md, "Texts"): a release changes a
     *   shipped text for new installations alone unless a migration brings it
     *   to the rows.
     * - A Duel step's texts: a text that is no longer the site's own words
     *   reads as the administrator's (DuelDefaultTexts), said as written —
     *   in the old wording, and with the plural form for three whatever the
     *   number.
     * - The published versions' Duel steps, as they froze them: a version is
     *   played from its snapshot, and its texts are read against the site's
     *   words of today the same way. A text frozen in the site's words was
     *   frozen to be said in the site's line, and becomes the new words so
     *   it still is; the rest of the snapshot stays as published.
     */
    public function up(): void
    {
        $this->bringPushTexts();
        $this->bringDuelStepTexts();
        $this->bringDuelVersionTexts();
    }

    private function bringPushTexts(): void
    {
        foreach (self::PUSH as $kind => $fields) {
            // Under the row's lock, as Growth → Notifications and Translation Center save it: a save during the deploy waits, and is never undone.
            DB::transaction(function () use ($kind, $fields): void {
                $row = DB::table('push_messages')->where('kind', $kind)->lockForUpdate()->first();

                if ($row === null) {
                    return;
                }

                // Only a language the row has is reworded, none added or removed, so what the backfill knows it lent
                // (lent_locales, rateguru:translations:backfill) stays true: a language there is never lent again.
                // Each reworded one is there already, the repository having lent it; one missing is put in.
                $lent = $row->lent_locales === null ? [] : json_decode((string) $row->lent_locales, true);
                $unlent = [];
                $changes = [];
                $oldEnglish = [];
                $reworded = [];

                foreach ($fields as $field => $pairs) {
                    $english = self::rewordingOf($row->{$field}, $pairs['en'] ?? []);

                    if ($english !== null) {
                        $changes[$field] = $english;
                        $oldEnglish[$field] = $row->{$field};
                    }

                    $stored = json_decode((string) $row->{"{$field}_translations"}, true);
                    [$translations, $reworded[$field]] = self::reword(is_array($stored) ? $stored : [], self::translationsOf($pairs));

                    if ($reworded[$field] !== []) {
                        $changes["{$field}_translations"] = json_encode($translations, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    }

                    foreach ($reworded[$field] as $locale) {
                        if (is_array($lent) && ! in_array("{$field}:{$locale}", $lent, true)) {
                            $unlent[] = "{$field}:{$locale}";
                        }
                    }
                }

                if ($unlent !== []) {
                    $changes['lent_locales'] = json_encode([...array_values($lent), ...$unlent], JSON_THROW_ON_ERROR);
                }

                if ($oldEnglish !== []) {
                    // A page of Growth → Notifications left open with the old English is told that it changed.
                    $changes['lock_version'] = $row->lock_version + 1;
                }

                if ($changes === []) {
                    return;
                }

                DB::table('push_messages')->where('id', $row->id)->update($changes);

                foreach ($oldEnglish as $field => $old) {
                    self::forgetSourcesOf("push_messages:{$row->id}:{$field}", $old, $reworded[$field]);
                }
            });
        }
    }

    private function bringDuelStepTexts(): void
    {
        $flows = DB::table('game_flow_steps')->where('type', 'duel')->distinct()->orderBy('flow_id')->pluck('flow_id');

        foreach ($flows as $flowId) {
            // Under the flow's lock, as the Flow tab saves it, and each step's, as Translation Center saves it.
            DB::transaction(function () use ($flowId): void {
                $flow = DB::table('game_flows')->where('id', $flowId)->lockForUpdate()->first(['id', 'lock_version']);

                if ($flow === null) {
                    return;
                }

                $steps = DB::table('game_flow_steps')->where('flow_id', $flowId)->where('type', 'duel')->orderBy('id')->lockForUpdate()->get(['id', 'texts', 'texts_translations']);
                $englishChanged = false;

                foreach ($steps as $step) {
                    $storedTexts = json_decode((string) $step->texts, true);
                    $storedTranslations = json_decode((string) $step->texts_translations, true);
                    $texts = is_array($storedTexts) ? $storedTexts : [];
                    $translations = is_array($storedTranslations) ? $storedTranslations : [];
                    $reworded = [];
                    $oldEnglish = [];

                    foreach (self::DUEL as $key => $pairs) {
                        $english = self::rewordingOf($texts[$key] ?? null, $pairs['en'] ?? []);

                        if ($english !== null) {
                            $oldEnglish[$key] = $texts[$key];
                            $texts[$key] = $english;
                        }

                        if (is_array($translations[$key] ?? null)) {
                            [$translations[$key], $reworded[$key]] = self::reword($translations[$key], self::translationsOf($pairs));
                        }
                    }

                    $reworded = array_filter($reworded);
                    $changes = [];

                    if ($oldEnglish !== []) {
                        $changes['texts'] = json_encode($texts, JSON_THROW_ON_ERROR);
                    }

                    if ($reworded !== []) {
                        $changes['texts_translations'] = json_encode($translations, JSON_THROW_ON_ERROR);
                    }

                    if ($changes === []) {
                        continue;
                    }

                    DB::table('game_flow_steps')->where('id', $step->id)->update($changes);

                    foreach ($oldEnglish as $key => $old) {
                        self::forgetSourcesOf("game_flow_steps:{$step->id}:{$key}", $old, $reworded[$key] ?? []);
                    }

                    $englishChanged = $englishChanged || $oldEnglish !== [];
                }

                if ($englishChanged) {
                    // A Flow tab left open with the old English is told that the flow changed, rather than saving it back.
                    DB::table('game_flows')->where('id', $flow->id)->update(['lock_version' => $flow->lock_version + 1]);
                }
            });
        }
    }

    private function bringDuelVersionTexts(): void
    {
        // Only the versions with a Duel step are read: their snapshot names the step's type, as json_encode writes it,
        // or with the space MySQL puts in the JSON it keeps normalised.
        $snapshot = match (DB::getDriverName()) {
            'pgsql' => 'snapshot::text',
            'mysql', 'mariadb' => 'cast(snapshot as char)',
            default => 'snapshot',
        };
        $versions = DB::table('game_versions')
            ->where(fn (Builder $query) => $query->whereRaw("{$snapshot} like ?", ['%"type":"duel"%'])->orWhereRaw("{$snapshot} like ?", ['%"type": "duel"%']))
            ->orderBy('id')
            ->pluck('id');

        foreach ($versions as $versionId) {
            DB::transaction(function () use ($versionId): void {
                $version = DB::table('game_versions')->where('id', $versionId)->lockForUpdate()->first(['id', 'snapshot']);
                $snapshot = $version === null ? null : json_decode((string) $version->snapshot, true);

                if (! is_array($snapshot) || ! is_array($snapshot['flow']['steps'] ?? null)) {
                    return;
                }

                $changed = false;

                foreach ($snapshot['flow']['steps'] as $index => $step) {
                    if (! is_array($step) || ($step['type'] ?? null) !== 'duel' || ! is_array($step['texts'] ?? null)) {
                        continue;
                    }

                    foreach (self::DUEL as $key => $pairs) {
                        if (! is_array($step['texts'][$key] ?? null)) {
                            continue;
                        }

                        // A frozen text holds its English and its translations as one map.
                        [$texts, $reworded] = self::reword($step['texts'][$key], $pairs);

                        if ($reworded !== []) {
                            $snapshot['flow']['steps'][$index]['texts'][$key] = $texts;
                            $changed = true;
                        }
                    }
                }

                if ($changed) {
                    DB::table('game_versions')->where('id', $version->id)->update(['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
                }
            });
        }
    }

    /**
     * The texts by language, each still in words before put in the words now,
     * and the languages that were.
     *
     * @param  array<array-key, mixed>  $texts  by language
     * @param  array<string, array<string, string>>  $pairs  by language, now by before
     * @return array{array<array-key, mixed>, list<string>}
     */
    private static function reword(array $texts, array $pairs): array
    {
        $reworded = [];

        foreach ($texts as $locale => $text) {
            $now = self::rewordingOf($text, $pairs[(string) $locale] ?? []);

            if ($now !== null) {
                $texts[$locale] = $now;
                $reworded[] = (string) $locale;
            }
        }

        return [$texts, $reworded];
    }

    /**
     * The words now of a text exactly as it was before, or null for any other.
     *
     * @param  array<string, string>  $pairs  now by before
     */
    private static function rewordingOf(mixed $text, array $pairs): ?string
    {
        return is_string($text) ? ($pairs[$text] ?? null) : null;
    }

    /**
     * @param  array<string, array<string, string>>  $pairs  by language
     * @return array<string, array<string, string>> the languages a translation is in: all but English
     */
    private static function translationsOf(array $pairs): array
    {
        return array_diff_key($pairs, ['en' => true]);
    }

    /**
     * The new English says what the old one did, so a translation made from
     * the old one, or reworded here, is not out of date for it: the deploy's
     * backfill records it anew (rateguru:translations:backfill). One made
     * from some other English was out of date before, and still is.
     *
     * @param  list<string>  $reworded
     */
    private static function forgetSourcesOf(string $unitId, string $oldEnglish, array $reworded): void
    {
        DB::table('project_translation_sources')
            ->where('unit_id', $unitId)
            ->where(fn (Builder $source) => $source->where('reference', $oldEnglish)->orWhereIn('locale', $reworded))
            ->delete();
    }

    public function down(): void
    {
        // Nothing to put back: a text reworded here is the site's own words now, and the old wording would read as an
        // administrator's. The texts are the project's from here on.
    }
};
