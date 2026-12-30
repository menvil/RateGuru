<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Two pushes' texts as config/push_messages.php shipped them until now,
     * each beside the one it ships now: by kind, field and language,
     * [before => now]. The come-back push promised new duels and posts that
     * nothing checks are there, and the top push a day's top five that the
     * page it opens does not show; both now say what they open. English
     * ("en") is the row's own column; the rest are its translations. Written
     * out here rather than read from the config, which a later release
     * changes again.
     */
    private const array PUSH = [
        'come_back' => [
            'title' => [
                'en' => ['New posts are waiting for you' => 'Come back and vote'],
                'ru' => ['Вас ждут новые посты' => 'Заходите голосовать'],
                'bg' => ['Чакат ви нови постове' => 'Елате пак и гласувайте'],
                'de' => ['Neue Beiträge warten auf Sie' => 'Schauen Sie wieder vorbei und stimmen Sie ab'],
                'es' => ['Le esperan publicaciones nuevas' => 'Vuelva y vote'],
                'fr' => ['De nouvelles publications vous attendent' => 'Revenez voter'],
                'it' => ['La aspettano nuovi post' => 'Torni a votare'],
                'pt' => ['Novas publicações esperam por você' => 'Volte e vote'],
                'tr' => ['Yeni gönderiler sizi bekliyor' => 'Tekrar gelin, oy verin'],
                'ja' => ['新しい投稿が待っています' => 'また投票しに来てください'],
                'pl' => ['Czekają na Ciebie nowe posty' => 'Wróć i zagłosuj'],
                'ro' => ['Vă așteaptă postări noi' => 'Reveniți și votați'],
                'el' => ['Σας περιμένουν νέες αναρτήσεις' => 'Επιστρέψτε και ψηφίστε'],
                'nl' => ['Nieuwe berichten om op te stemmen' => 'Kom terug en stem'],
                'hu' => ['Új bejegyzések várják Önt' => 'Jöjjön vissza, és szavazzon'],
                'cs' => ['Čekají na vás nové příspěvky' => 'Vraťte se a hlasujte'],
                'sk' => ['Čakajú na vás nové príspevky' => 'Vráťte sa a hlasujte'],
                'sr' => ['Чекају вас нове објаве' => 'Вратите се и гласајте'],
                'hr' => ['Čekaju vas nove objave' => 'Vratite se i glasajte'],
                'sl' => ['Čakajo vas nove objave' => 'Vrnite se in glasujte'],
                'fi' => ['Uusia julkaisuja odottaa sinua' => 'Tule takaisin äänestämään'],
                'sv' => ['Nya inlägg väntar på dig' => 'Kom tillbaka och rösta'],
                'nb' => ['Nye innlegg venter på deg' => 'Kom tilbake og stem'],
                'da' => ['Nye opslag venter på dig' => 'Kom tilbage og stem'],
                'et' => ['Uued postitused ootavad teid' => 'Tulge tagasi hääletama'],
                'lt' => ['Jūsų laukia nauji įrašai' => 'Grįžkite ir balsuokite'],
                'lv' => ['Jūs gaida jauni ieraksti' => 'Atgriezieties un balsojiet'],
                'uk' => ['На вас чекають нові дописи' => 'Заходьте голосувати'],
                'zh' => ['新帖子在等您' => '回来投票吧'],
                'ka' => ['ახალი პოსტები გელოდებათ' => 'დაბრუნდით და მიეცით ხმა'],
                'is' => ['Nýjar færslur bíða þín' => 'Komdu aftur og kjóstu'],
                'th' => ['มีโพสต์ใหม่รอคุณอยู่' => 'กลับมาโหวตกันเถอะ'],
                'vi' => ['Bài đăng mới đang chờ bạn' => 'Quay lại và bình chọn nhé'],
                'fil' => ['May mga bagong post para sa iyo' => 'Bumalik ka at bumoto'],
                'ms' => ['Siaran baharu menanti anda' => 'Kembali dan undi'],
                'cnr' => ['Čekaju vas nove objave' => 'Vratite se i glasajte'],
                'bs' => ['Čekaju vas nove objave' => 'Vratite se i glasajte'],
                'mk' => ['Ве чекаат нови објави' => 'Вратете се и гласајте'],
                'sq' => ['Postime të reja po ju presin' => 'Kthehuni dhe votoni'],
                'hi' => ['नई पोस्ट आपका इंतज़ार कर रही हैं' => 'वापस आएँ और वोट करें'],
                'bn' => ['নতুন পোস্ট আপনার অপেক্ষায়' => 'ফিরে আসুন, ভোট দিন'],
                'id' => ['Postingan baru menunggu Anda' => 'Kembali dan beri suara'],
                'ar' => ['منشورات جديدة بانتظارك' => 'عُد وصوّت'],
                'ur' => ['نئی پوسٹس آپ کی منتظر ہیں' => 'واپس آئیں اور ووٹ دیں'],
                'he' => ['פוסטים חדשים מחכים לך' => 'חוזרים להצביע'],
            ],
            'body' => [
                'en' => ['Fresh duels and posts since your last visit. Come and vote.' => 'Browse the feed and vote for the posts you like.'],
                'ru' => ['С вашего прошлого визита появились новые дуэли и посты. Заходите голосовать.' => 'Посмотрите ленту и проголосуйте за понравившиеся посты.'],
                'bg' => ['От последното ви посещение има нови дуели и постове. Елате да гласувате.' => 'Разгледайте лентата и гласувайте за постовете, които ви харесват.'],
                'de' => ['Neue Duelle und Beiträge seit Ihrem letzten Besuch. Stimmen Sie mit ab.' => 'Sehen Sie sich den Feed an und stimmen Sie für die Beiträge ab, die Ihnen gefallen.'],
                'es' => ['Desde su última visita hay nuevos duelos y publicaciones. Venga a votar.' => 'Eche un vistazo a las publicaciones y vote por las que le gusten.'],
                'fr' => ['De nouveaux duels et de nouvelles publications depuis votre dernière visite. Venez voter.' => 'Parcourez le fil et votez pour les publications qui vous plaisent.'],
                'it' => ['Dalla sua ultima visita ci sono nuovi duelli e post. Venga a votare.' => 'Scorra il feed e voti i post che le piacciono.'],
                'pt' => ['Há novos duelos e publicações desde sua última visita. Volte e vote.' => 'Veja o feed e vote nas publicações de que você gostar.'],
                'tr' => ['Son ziyaretinizden beri yeni düellolar ve gönderiler var. Gelin, oy verin.' => 'Akışa göz atın ve beğendiğiniz gönderilere oy verin.'],
                'ja' => ['前回のご訪問のあと、新しいデュエルと投稿が増えました。ぜひ投票しに来てください。' => 'フィードを見て、気に入った投稿に投票してください。'],
                'pl' => ['Od Twojej ostatniej wizyty pojawiły się nowe pojedynki i posty. Wpadnij i zagłosuj.' => 'Przejrzyj kanał i zagłosuj na posty, które Ci się podobają.'],
                'ro' => ['De la ultima vizită au apărut dueluri și postări noi. Reveniți și votați.' => 'Răsfoiți fluxul și votați postările care vă plac.'],
                'el' => ['Νέες μονομαχίες και αναρτήσεις από την τελευταία σας επίσκεψη. Ελάτε να ψηφίσετε.' => 'Δείτε τη ροή και ψηφίστε τις αναρτήσεις που σας αρέσουν.'],
                'nl' => ['Sinds uw laatste bezoek zijn er nieuwe duels en berichten. Kom stemmen.' => 'Bekijk de feed en stem op de berichten die u leuk vindt.'],
                'hu' => ['Legutóbbi látogatása óta új párbajok és bejegyzések érkeztek. Jöjjön, szavazzon!' => 'Böngéssze a hírfolyamot, és szavazzon azokra a bejegyzésekre, amelyek tetszenek Önnek.'],
                'cs' => ['Od vaší poslední návštěvy přibyly nové duely i příspěvky. Přijďte hlasovat.' => 'Projděte si kanál a hlasujte pro příspěvky, které se vám líbí.'],
                'sk' => ['Od vašej poslednej návštevy pribudli nové duely a príspevky. Príďte hlasovať.' => 'Prezrite si kanál a hlasujte za príspevky, ktoré sa vám páčia.'],
                'sr' => ['Од ваше последње посете стигли су нови дуели и објаве. Дођите и гласајте.' => 'Погледајте фид и гласајте за објаве које вам се допадају.'],
                'hr' => ['Od vašeg zadnjeg posjeta stigli su novi dvoboji i objave. Dođite i glasajte.' => 'Pregledajte objave i glasajte za one koje vam se sviđaju.'],
                'sl' => ['Od vašega zadnjega obiska so tu novi dvoboji in objave. Pridite glasovat.' => 'Preglejte vir objav in glasujte za tiste, ki so vam všeč.'],
                'fi' => ['Viime käyntisi jälkeen on tullut uusia kaksintaisteluja ja julkaisuja. Tule äänestämään.' => 'Selaa syötettä ja äänestä julkaisuja, joista pidät.'],
                'sv' => ['Nya dueller och inlägg sedan sist. Kom och rösta.' => 'Bläddra i flödet och rösta på inläggen du gillar.'],
                'nb' => ['Nye dueller og innlegg siden sist du var innom. Kom og stem.' => 'Bla gjennom feeden og stem på innleggene du liker.'],
                'da' => ['Der er nye dueller og opslag, siden du sidst var her. Kom og stem.' => 'Kig feedet igennem, og stem på de opslag, du kan lide.'],
                'et' => ['Pärast teie viimast külastust on lisandunud uusi duelle ja postitusi. Tulge hääletama.' => 'Sirvige voogu ja andke hääl postitustele, mis teile meeldivad.'],
                'lt' => ['Nuo paskutinio apsilankymo atsirado naujų dvikovų ir įrašų. Užsukite balsuoti.' => 'Peržiūrėkite srautą ir balsuokite už jums patinkančius įrašus.'],
                'lv' => ['Kopš pēdējā apmeklējuma ir jauni dueļi un ieraksti. Nāciet balsot.' => 'Pārlūkojiet plūsmu un balsojiet par ierakstiem, kas jums patīk.'],
                'uk' => ['Після вашого останнього візиту з’явилися нові дуелі й дописи. Заходьте й голосуйте.' => 'Перегляньте стрічку й проголосуйте за дописи, що сподобалися.'],
                'zh' => ['您上次来访后，又有了新的对决和帖子。快来投票吧。' => '浏览信息流，为您喜欢的帖子投票。'],
                'ka' => ['თქვენი ბოლო ვიზიტის შემდეგ ახალი დუელები და პოსტები გამოჩნდა. შემოდით და მიეცით ხმა.' => 'დაათვალიერეთ ლენტი და მიეცით ხმა პოსტებს, რომლებიც მოგწონთ.'],
                'is' => ['Ný einvígi og færslur hafa bæst við síðan þú kíktir síðast. Komdu og kjóstu.' => 'Skoðaðu strauminn og kjóstu um færslurnar sem þér líkar við.'],
                'th' => ['มีดวลและโพสต์ใหม่ ๆ ตั้งแต่ครั้งล่าสุดที่คุณมา แวะมาโหวตกันเลย' => 'ดูฟีดแล้วโหวตให้โพสต์ที่คุณชอบ'],
                'vi' => ['Có trận đấu tay đôi và bài đăng mới từ lần ghé trước. Vào bình chọn nhé.' => 'Xem bảng tin và bình chọn cho những bài đăng bạn thích.'],
                'fil' => ['May mga bagong duel at post mula noong huli kang bumisita. Halika’t bumoto.' => 'Tingnan ang feed at bumoto sa mga post na gusto mo.'],
                'ms' => ['Ada duel dan siaran baharu sejak kali terakhir anda ke sini. Singgahlah untuk mengundi.' => 'Lihat suapan dan undi siaran yang anda suka.'],
                'cnr' => ['Od vaše posljednje posjete stigli su novi dueli i objave. Dođite i glasajte.' => 'Pregledajte objave i glasajte za one koje vam se dopadaju.'],
                'bs' => ['Od vaše zadnje posjete stigli su novi dueli i objave. Navratite i glasajte.' => 'Pregledajte objave i glasajte za one koje vam se sviđaju.'],
                'mk' => ['По вашата последна посета се појавија нови дуели и објави. Дојдете и гласајте.' => 'Разгледајте го фидот и гласајте за објавите што ви се допаѓаат.'],
                'sq' => ['Që nga vizita juaj e fundit ka duele dhe postime të reja. Ejani të votoni.' => 'Shfletoni rrjedhën dhe votoni për postimet që ju pëlqejnë.'],
                'hi' => ['आपके पिछली बार आने के बाद नए मुकाबले और नई पोस्ट आई हैं। आएँ, वोट करें।' => 'फ़ीड देखें और जो पोस्ट आपको पसंद हों, उन पर वोट करें।'],
                'bn' => ['আপনার শেষবার আসার পর নতুন ডুয়েল আর পোস্ট এসেছে। আসুন, ভোট দিন।' => 'ফিড ঘুরে দেখুন আর যেসব পোস্ট ভালো লাগে, সেগুলোতে ভোট দিন।'],
                'id' => ['Ada duel dan postingan baru sejak kunjungan terakhir Anda. Ayo beri suara!' => 'Lihat feed dan beri suara untuk postingan yang Anda sukai.'],
                'ar' => ['مبارزات ومنشورات جديدة منذ آخر زيارة. تعال وصوّت.' => 'تصفّح المنشورات وصوّت لما يعجبك منها.'],
                'ur' => ['آپ کے پچھلی بار آنے کے بعد نئے مقابلے اور پوسٹس آ چکی ہیں۔ آئیں، ووٹ دیں۔' => 'فیڈ دیکھیں اور جو پوسٹس آپ کو پسند ہوں ان پر ووٹ دیں۔'],
                'he' => ['מאז הביקור האחרון שלך נוספו דו־קרבות ופוסטים. הגיע הזמן להצביע.' => 'עוברים על הפיד ומצביעים על הפוסטים שמוצאים חן בעיניך.'],
            ],
        ],
        'top_of_day' => [
            'title' => [
                'en' => ['Top 5 of the day' => 'Top posts'],
                'ru' => ['Топ-5 за день' => 'Лучшие посты'],
                'bg' => ['Топ 5 за деня' => 'Най-добрите постове'],
                'de' => ['Top 5 des Tages' => 'Top-Beiträge'],
                'es' => ['Las 5 mejores del día' => 'Las mejores publicaciones'],
                'fr' => ['Top 5 du jour' => 'Les meilleures publications'],
                'it' => ['I 5 migliori di oggi' => 'I post migliori'],
                'pt' => ['Top 5 do dia' => 'As melhores publicações'],
                'tr' => ['Günün en iyi 5’i' => 'En iyi gönderiler'],
                'ja' => ['今日のトップ5' => '人気の投稿'],
                'pl' => ['5 najlepszych dzisiaj' => 'Najlepsze posty'],
                'ro' => ['Top 5 al zilei' => 'Cele mai bune postări'],
                'el' => ['Οι 5 κορυφαίες αναρτήσεις της ημέρας' => 'Κορυφαίες αναρτήσεις'],
                'nl' => ['Top 5 van de dag' => 'Topberichten'],
                'hu' => ['A nap 5 legnépszerűbb bejegyzése' => 'A legjobb bejegyzések'],
                'cs' => ['Dnešní top 5' => 'Nejlepší příspěvky'],
                'sk' => ['Top 5 dňa' => 'Najlepšie príspevky'],
                'sr' => ['Топ 5 данас' => 'Најбоље објаве'],
                'hr' => ['Top 5 dana' => 'Najbolje objave'],
                'sl' => ['Top 5 dneva' => 'Najboljše objave'],
                'fi' => ['Päivän 5 parasta' => 'Parhaat julkaisut'],
                'sv' => ['Dagens topp 5' => 'Toppinlägg'],
                'nb' => ['Dagens topp 5' => 'Toppinnlegg'],
                'da' => ['Dagens top 5' => 'Topopslag'],
                'et' => ['Päeva 5 parimat' => 'Parimad postitused'],
                'lt' => ['Dienos TOP 5' => 'Geriausi įrašai'],
                'lv' => ['Dienas top 5' => 'Labākie ieraksti'],
                'uk' => ['Топ-5 за день' => 'Найкращі дописи'],
                'zh' => ['今日热门 Top 5' => '最佳帖子'],
                'ka' => ['დღის ტოპ 5' => 'საუკეთესო პოსტები'],
                'is' => ['Topp 5 dagsins' => 'Bestu færslurnar'],
                'th' => ['5 อันดับยอดนิยมวันนี้' => 'โพสต์ยอดนิยม'],
                'vi' => ['Top 5 hôm nay' => 'Bài đăng hay nhất'],
                'fil' => ['Top 5 ngayong araw' => 'Mga nangungunang post'],
                'ms' => ['5 teratas hari ini' => 'Siaran teratas'],
                'cnr' => ['Top 5 danas' => 'Najbolje objave'],
                'bs' => ['Top 5 danas' => 'Najbolje objave'],
                'mk' => ['Топ 5 за денес' => 'Најдобри објави'],
                'sq' => ['5 më të mirat e ditës' => 'Postimet më të mira'],
                'hi' => ['आज की टॉप 5 पोस्ट' => 'टॉप पोस्ट'],
                'bn' => ['আজকের সেরা 5' => 'সেরা পোস্ট'],
                'id' => ['5 teratas hari ini' => 'Postingan teratas'],
                'ar' => ['أفضل 5 اليوم' => 'أفضل المنشورات'],
                'ur' => ['آج کی ٹاپ 5 پوسٹس' => 'ٹاپ پوسٹس'],
                'he' => ['5 המובילים של היום' => 'הפוסטים המובילים'],
            ],
            'body' => [
                'en' => ['The posts people voted on most today.' => 'See the top-rated posts on the site.'],
                'ru' => ['Посты, за которые сегодня голосовали чаще всего.' => 'Посмотрите посты с самым высоким рейтингом.'],
                'bg' => ['Постовете с най-много гласове днес.' => 'Вижте постовете с най-висок рейтинг в сайта.'],
                'de' => ['Die Beiträge mit den meisten Stimmen heute.' => 'Sehen Sie sich die am besten bewerteten Beiträge der Website an.'],
                'es' => ['Las publicaciones que más votos recibieron hoy.' => 'Vea las publicaciones mejor valoradas del sitio.'],
                'fr' => ['Les publications qui ont reçu le plus de votes aujourd’hui.' => 'Découvrez les publications les mieux notées du site.'],
                'it' => ['I post che hanno ricevuto più voti oggi.' => 'Guardi i post con il punteggio più alto sul sito.'],
                'pt' => ['As publicações mais votadas hoje.' => 'Veja as publicações mais bem avaliadas do site.'],
                'tr' => ['Bugün en çok oy alan gönderiler.' => 'Sitedeki en yüksek puanlı gönderilere göz atın.'],
                'ja' => ['今日、最も多く投票された投稿です。' => 'サイトで最も評価の高い投稿をご覧ください。'],
                'pl' => ['Posty, które zdobyły dziś najwięcej głosów.' => 'Zobacz najwyżej oceniane posty w serwisie.'],
                'ro' => ['Postările cu cele mai multe voturi de azi.' => 'Vedeți postările cu cele mai bune evaluări de pe site.'],
                'el' => ['Οι αναρτήσεις που πήραν τις περισσότερες ψήφους σήμερα.' => 'Δείτε τις αναρτήσεις με την υψηλότερη βαθμολογία στον ιστότοπο.'],
                'nl' => ['De berichten waarop vandaag het meest is gestemd.' => 'Bekijk de best beoordeelde berichten op de site.'],
                'hu' => ['A mai nap legtöbb szavazatot kapott bejegyzései.' => 'Nézze meg az oldal legjobbra értékelt bejegyzéseit.'],
                'cs' => ['Příspěvky, o kterých se dnes nejvíc hlasovalo.' => 'Podívejte se na nejlépe hodnocené příspěvky na webu.'],
                'sk' => ['Príspevky, o ktorých sa dnes najviac hlasovalo.' => 'Pozrite si najlepšie hodnotené príspevky na webe.'],
                'sr' => ['Објаве које су данас добиле највише гласова.' => 'Погледајте најбоље оцењене објаве на сајту.'],
                'hr' => ['Objave s najviše glasova danas.' => 'Pogledajte najbolje ocijenjene objave na stranici.'],
                'sl' => ['Objave, ki so danes prejele največ glasov.' => 'Oglejte si najbolje ocenjene objave na spletnem mestu.'],
                'fi' => ['Tänään eniten ääniä saaneet julkaisut.' => 'Katso sivuston parhaiten arvioidut julkaisut.'],
                'sv' => ['Inläggen som fått flest röster idag.' => 'Se de högst rankade inläggen på webbplatsen.'],
                'nb' => ['Innleggene som fikk flest stemmer i dag.' => 'Se de høyest rangerte innleggene på nettstedet.'],
                'da' => ['De opslag, der har fået flest stemmer i dag.' => 'Se de bedst bedømte opslag på siden.'],
                'et' => ['Postitused, mis said täna kõige rohkem hääli.' => 'Vaadake saidi kõrgeima hinnanguga postitusi.'],
                'lt' => ['Šiandien daugiausia balsų sulaukę įrašai.' => 'Peržiūrėkite aukščiausiai įvertintus svetainės įrašus.'],
                'lv' => ['Šodien visvairāk balsu saņēmušie ieraksti.' => 'Apskatiet vietnes visaugstāk novērtētos ierakstus.'],
                'uk' => ['Дописи, за які сьогодні голосували найчастіше.' => 'Перегляньте дописи з найвищим рейтингом.'],
                'zh' => ['今天获得最多投票的帖子。' => '查看本站评分最高的帖子。'],
                'ka' => ['პოსტები, რომლებმაც დღეს ყველაზე მეტი ხმა მიიღეს.' => 'ნახეთ საიტზე ყველაზე მაღალი რეიტინგის მქონე პოსტები.'],
                'is' => ['Færslurnar sem fengu flest atkvæði í dag.' => 'Skoðaðu hæst metnu færslurnar á vefnum.'],
                'th' => ['โพสต์ที่มีคนโหวตมากที่สุดวันนี้' => 'ดูโพสต์ที่ได้คะแนนสูงสุดบนเว็บไซต์'],
                'vi' => ['Những bài đăng được bình chọn nhiều nhất hôm nay.' => 'Xem những bài đăng được đánh giá cao nhất trên trang.'],
                'fil' => ['Mga post na pinakamaraming boto ang natanggap ngayong araw.' => 'Tingnan ang mga post na may pinakamataas na rating sa site.'],
                'ms' => ['Siaran yang paling banyak menerima undian hari ini.' => 'Lihat siaran dengan penilaian tertinggi di laman ini.'],
                'cnr' => ['Objave koje su danas dobile najviše glasova.' => 'Pogledajte najbolje ocijenjene objave na sajtu.'],
                'bs' => ['Objave koje su danas dobile najviše glasova.' => 'Pogledajte najbolje ocijenjene objave na stranici.'],
                'mk' => ['Објавите за кои денес се гласало најмногу.' => 'Погледнете ги најдобро оценетите објави на сајтот.'],
                'sq' => ['Postimet që morën më shumë vota sot.' => 'Shihni postimet me vlerësimin më të lartë në sajt.'],
                'hi' => ['वे पोस्ट जिन पर आज लोगों ने सबसे ज़्यादा वोट किए।' => 'साइट की सबसे ऊँची रेटिंग वाली पोस्ट देखें।'],
                'bn' => ['আজ যেসব পোস্টে সবচেয়ে বেশি ভোট পড়েছে।' => 'সাইটের সর্বোচ্চ রেটিংয়ের পোস্টগুলো দেখুন।'],
                'id' => ['Postingan yang paling banyak mendapat suara hari ini.' => 'Lihat postingan dengan peringkat tertinggi di situs ini.'],
                'ar' => ['المنشورات التي نالت أكبر عدد من الأصوات اليوم.' => 'شاهد المنشورات الأعلى تقييمًا على الموقع.'],
                'ur' => ['وہ پوسٹس جنہیں آج سب سے زیادہ ووٹ ملے۔' => 'سائٹ پر سب سے بہتر ریٹنگ والی پوسٹس دیکھیں۔'],
                'he' => ['הפוסטים שקיבלו הכי הרבה הצבעות היום.' => 'כדאי לראות את הפוסטים עם הדירוג הגבוה ביותר באתר.'],
            ],
        ],
    ];

    public function up(): void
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
                $lent = $row->lent_locales === null ? [] : json_decode((string) $row->lent_locales, true);
                $unlent = [];
                $changes = [];
                $oldEnglish = [];
                $reworded = [];

                foreach ($fields as $field => $pairs) {
                    $english = self::rewordingOf($row->{$field}, $pairs['en']);

                    if ($english !== null) {
                        $changes[$field] = $english;
                        $oldEnglish[$field] = $row->{$field};
                    }

                    $stored = json_decode((string) $row->{"{$field}_translations"}, true);
                    [$translations, $reworded[$field]] = self::reword(is_array($stored) ? $stored : [], array_diff_key($pairs, ['en' => true]));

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

                // A language reworded here is made from the new English, whether this changed the English or an
                // administrator had already put it in those words: its record of an older English goes.
                foreach ($fields as $field => $pairs) {
                    if (in_array($changes[$field] ?? $row->{$field}, $pairs['en'], true)) {
                        self::forgetSourcesOf("push_messages:{$row->id}:{$field}", $reworded[$field]);
                    }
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
     * The new English says something else than the old one did, so every
     * translation made from the old one is out of date, and Translation
     * Center tells it so by the English its record names. Only a language
     * reworded here translates the new English: its record is let go, and the
     * deploy's backfill records it anew (rateguru:translations:backfill).
     *
     * @param  list<string>  $reworded
     */
    private static function forgetSourcesOf(string $unitId, array $reworded): void
    {
        if ($reworded === []) {
            return;
        }

        DB::table('project_translation_sources')->where('unit_id', $unitId)->whereIn('locale', $reworded)->delete();
    }

    public function down(): void
    {
        // Nothing to put back: a text reworded here is the site's own words now, and the old wording would read as an
        // administrator's. The texts are the project's from here on.
    }
};
