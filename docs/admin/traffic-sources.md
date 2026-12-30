# Traffic sources — operator guide

Growth → Traffic sources (`/admin/traffic-sources`), for active administrators.

## Switching it on

1. Sources → Tracking: check the IP database says what it serves (Update now
   fetches one within a minute). GeoLite2 City is the default; DB-IP City Lite
   stands in by itself while GeoLite2 has no database file.
2. Switch on **Record visits** and save. Unpaid visits appear under Logs →
   Clicks, with their country and device. **Record site visits**, right under
   it, records the feed, posts, profiles, the static pages, signing in and up
   and saved posts too — one visit a session (a new session starts each time
   the browser comes from another site, a search or a link with campaign tags
   of its own, or after 30 minutes away; a move inside the site or a page
   opened with no referrer — a bookmark, a typed address — within those 30
   minutes continues it), with the visitor
   cookie on every such page and the posts it opens kept for 90 days,
   so update the privacy page first (below). It ships switched off. Those
   visits are for Growth → Analytics (docs/admin/analytics.md): nothing on
   Traffic sources, no worth and no postback changes with them. It can only be
   on while Record visits is.
3. **Add source** → PopAds (or another network). Fill in what the preset asks
   (its note at the top of the editor) and save.
4. Campaigns → Get the link: choose the source and a game, paste the link as
   the target URL of the network's campaigns. Check a link reads a pasted link
   the way the server reads a click, and says so when its page takes no paid
   click — anything but a game or one of the site's own pages, such as a
   password page.
5. Run a small campaign; its clicks appear, and its campaign shows up by itself,
   as New. With the source's API connected, what the network says of a campaign
   is read within minutes and shown in its panel as the network gave it, never
   to be typed over ("What each network gives" lists it). The panel takes
   the rest — all of it without an API — and says which is which: "Name, format
   and countries from the ExoClick API · synced 17 Nov 12:00; devices typed in
   here". A field the network gives but wasn't asked for yet says **Not read
   yet**. Then choose the campaign's stage (Testing, Optimising or Scaling) to
   take it out of New.
6. Connect the source's API in its editor → Blocking: a field for each thing
   its network asks for, with where to find it. None of them is shown again. A
   day's spend closes once the network's figures came whole. Some networks' keys
   work for so long and no longer: from 30 days before its last day the
   editor says "This key stops working by 25 Nov 2027", and the Sources list
   says it beside the API's state. Make a new token in the network and enter it
   with **Reconnect**; the old one can't be extended. The day is counted from
   when you typed the token in, so one made earlier stops earlier.
7. Value → What a new user is worth: price the outcomes once for the whole
   site — a confirmed account, its two bonuses, and a sign-in to an account the
   visitor already had (not a new user; $0 until you set it). A game's Value
   tab shows what they make each step worth and links back here for both.
   When an account from one network is worth more (or less) to you than from
   another, type its own price in Value → Accounts by source → **Account
   price**, beside what its accounts brought on average in the period, and
   **Save prices** (the button under the prices or the one under the table:
   both save everything as one new set). Blank gives it the site's price
   again. The bonuses and the country group's worth still apply on top; unpaid
   traffic always counts the site's price. Like any price change it never
   rewrites the past: visits that came before keep the price they came under,
   and postbacks already sent keep their value. A source's editor (Sources →
   the source → Spend) shows its account price, its own or the site's, with a
   link here. On a game's Value tab, picking that source shows its steps at
   its own price; All sources mixes the sources' own prices in as their
   accounts came, and says so.
   With the Funnels tab on, any goal can have a price too: Value → **Other
   goals with a price** → **+ Goal**, type it and **Save prices**. To begin
   with those count only in **Worth by goals, beside today's** under it: each step
   with the chance of every goal with a price, what that is worth, both worths
   and the difference, for the game, source, device and countries you pick. A new
   goal is counted within a few minutes, from visits at least two weeks old; "Why
   the two differ" under the table says what each way counts.
   When the table looks right, **What the worth counts** → **Count by goals**
   puts it in force: every visit from then on is worth the goals it brings and
   may still bring, and reports, the games' pages and the `{value}` of postbacks
   follow. A network that bids by value can start to spend differently, so look
   at the differences first. Visits that came before keep counting as when they
   came, and postbacks already sent keep their value. **Count by accounts again** takes
   it back the same way, for the visits from then on. Until a goal with a price
   has been counted, the button waits and says for which. Both changes stand in
   **Price changes** with who made them.
8. On **Traffic sources → Value → Values set by hand**, set the other steps of
   a game by hand while the data is thin: **Set a step**, pick the game and the
   step, type what it is worth and when it counts — always, or while a slice has
   fewer than 30 accounts — with a note why. The pencil and the bin change it
   and take it off. A game's Value tab shows them beside the worked-out worth,
   and its pencils lead there; then add a postback rule, **Send test**, and switch on **Send
   postbacks**. Send test calls the address with a made-up click ID and says
   what the network answered (its body, or the header a rule reads). PopAds
   refuses every click ID it did not issue, so its test always comes back
   rejected — with `X-PopAds-EC: InvalidEnvironmentException…`, even with a
   wrong aid: check a PopAds rule with a real click's postback in Logs →
   Postbacks. Adnium's and AdZumo's postback address carries the API key itself,
   the one that opens the whole account: whoever can open the source's editor
   can read it there. Send a network one event per click on each of its goals: two
   rules on one goal are counted as two conversions and their worth added up,
   and the editor says so.
   For a network that learns from conversions, choose the step its campaigns
   should buy (the flow's goal, or Halfway or Game finished while accounts are
   few). For one that bids on value, choose **Visit settled**: once a visit
   came to rest — its account confirmed, 30 minutes without a step, or a day
   after the click — it tells the best worth the visit reached. Give a Visit
   settled rule a floor (Game started by default) unless the network bids on
   value. Country groups start at Tier 1 100 %, Tier 2 60 %, every other
   country 30 % (Value → Country groups).
   For anything else, choose **A goal from Funnels** as the rule's When: a goal
   of Analytics → Funnels, sent when it is reached or at a step on the way, for
   every campaign or for one. The network is told once per click, a minute or
   two after, and only of what is reached from the moment the rule is on. If
   the goal can take longer than the network keeps a click, the editor says so:
   whoever gets there later is counted in Logs → Milestones and not sent.
   The goal's own screen in Analytics → Funnels shows what came of it, and its
   **Tell a network…** leads here with the rule begun.
   Archiving the goal switches its postbacks off, and restoring it leaves them
   off; to delete it, or to make it no goal, remove its postbacks first.
9. Block by hand first, then through the API on a test campaign, then let the
   block rule do it by itself (only once the connector is verified).

## Blocking

You block by hand in Report → Sites & zones: tick sites or zones, then
**Block**, or **Copy IDs** for the network's own blacklist. **Select all**
ticks every row that matches, however many: Block and Push again (below)
take them 200 at a time, each 200 a line of its own in Logs → Blocks; if
one 200 is refused, those already through are unticked and the rest stay
ticked to try again. With
the source's API connected the block is queued and reaches the network within a minute;
without it the block is only marked here, and the IDs go into the network's
blacklist by hand. Beside the button the page says which it will be, before you
press it: "3 go to PopAds through its API · 2 are only marked here: block them in
the JuicyAds panel". Those only marked stay ticked, so **Copy IDs** gives them to
you; **Clear** unticks them. Sources and Add source say of each network whether it blocks
through its API, by hand only, or once an hour. **Unblock** works the same way: a block marked here goes at
once; one on the network's list — or that may be, its block having failed
only because the network was slow or down — shows **Unblocking…** until the
network has taken it off, within a minute — off every campaign whose list
holds it. One every campaign refused goes at once. Should
the network refuse, the site stays blocked and its badge says **Blocked ·
unblock failed** (or **Partly blocked · unblock failed** when some campaigns
took it off) with the network's reason — Unblock again to try again. Taking a
PopAds campaign's last sites off its exclusion list turns that campaign's site
targeting off (PopAds keeps no empty list to exclude); a list shared with
other campaigns that would be left empty is not changed — take its last sites
off in the PopAds panel.

A block through the API goes to every campaign of the source, and each site
or zone is judged by what each campaign's list holds afterwards. A campaign
that comes later — its first click — gets RateGuru's blocks by itself within
minutes, and so does one whose list the six-hourly read finds without one;
only what it lacked is sent, and only to it. One that missed a block only
because the network was slow, down or busy gets it again after the next
read of the lists, once a read. Never one that refused a block, or had it
taken off in the network's panel: that stays as it is until you press
**Push again**. The badge in Sites & zones says where it stands:

- **Marked · block by hand** — marked here and nowhere else: no network was told.
  Tick it, **Copy IDs**, and block it in the network's own panel; RateGuru can't
  see whether you did. **Marked · still sending** means its clicks still come an
  hour later;
- **Blocked** — on every campaign's list (**Blocked · still sending** while
  clicks still come through a campaign that holds it);
- **Partly blocked · 2 of 3 campaigns** — on some lists, not all: its tip
  names each campaign it isn't on and why (the network refused it, or it was
  taken off there in the network's panel). A campaign that came after the
  block gets it within minutes, and never makes it partly blocked; one that
  ends without taking it no longer counts;
- **Not blocked on the network** — no campaign took it, with the reason;
- **Taken off on the network** — it was on the lists, and someone took it
  off them in the network's own panel. RateGuru never puts it back by itself,
  nor sends it to a new campaign: **Push again** puts it back, **Unblock**
  lets it go;
- **Blocked on PopAds** (or another network) — blocked in the network's own panel,
  not by RateGuru, its tip saying on how many campaigns' lists (below);
  **Blocked on PopAds · unblock failed** when you unblocked it and a campaign
  refused to take it off.

In the Blocked segment, **Push again** sends the ticked blocks to the
network's lists again, to every campaign — for one partly blocked, refused,
taken off in the panel, or still sending clicks. One marked by hand, or
blocked in the network's panel, pushed again becomes RateGuru's own block,
sent through the API.

**Sites and zones blocked in the network's panel.** Every six hours the sync
reads each campaign's block list — the sites, and on some networks the zones,
blocked there — and changes nothing. A site or zone on a list that
RateGuru didn't block shows as **Blocked on PopAds**, "Blocked in the PopAds
panel, not by RateGuru", with how many campaigns' lists hold it: it is counted
under Blocked, Worth blocking and the block rule leave it alone, and Logs →
Blocks says what was found. Its clicks count as still sent only through a
campaign whose list holds it. Taken off those lists in the panel later, it
stops showing as blocked at the next read, and the block rule leaves it alone
for 30 days, as a site you unblock here. A list that can't be read changes
nothing — the spend sync carries on, and the next read tries again; until
then the source's Blocking pane says whose list and why, "Couldn't read EU
popunder's block list at 17 Nov 12:00: The network's API is down…". RateGuru
never takes a site off a network's list that it didn't put there — unless you press **Unblock** on that
very row, which takes it off the lists that hold it like any other block. A
block of RateGuru's own taken off a list in the panel shows **Partly
blocked**, or **Taken off on the network** once it is off them all. Logs →
Blocks says **Taken off in the panel** for what is off every list it was on,
and **Taken off some lists in the panel** for what is still on others.

**What each network gives.** A network with an API gives what its row says; the
rest of a campaign you type in. Every one but PopAds is still **Unverified**: it
reads, and blocks when you ask, but the block rule doesn't use it until its
spend has matched the network's own panel.

| Network | Spend by | Of a campaign | Blocks |
|---|---|---|---|
| PopAds | site | name, format, countries, bid, budget | sites |
| ExoClick | site and zone | name, format, countries | sites, zones |
| TrafficFactory | zone | name, format, countries | zones |
| Adnium, AdZumo | site | nothing | sites |
| PopCash | site | name, format, countries, bid, budget | sites |
| TrafficStars | zone | name, format, countries, bid, budget | sites, zones |
| Kadam | site | name, format, countries, bid, budget | sites |
| TrafficJunky | campaign | name, format, countries, devices, budget | nothing |
| JuicyAds | site | name, format, countries | nothing |
| TrafficHaus | campaign | nothing | nothing |
| Adsterra | zone | name, format, countries, bid, budget | zones |
| Mondiad | site | name, format, countries, bid, budget | sites, zones |
| ReachEffect | site and zone | name, format, countries, devices, bid, budget | sites, zones |
| AdOperator | site | name, format, countries, bid, budget | sites |
| Clickadu | zone | name, format, countries, bid, budget | zones |
| HilltopAds | zone | name | zones |
| Push.House | site | name, format, countries | sites |
| Youtarget | zone | name, format, countries, bid, budget | zones |
| AdMaven | site and zone | name, format, countries, bid, budget | sites, zones |
| Adexium | site | name, format, countries, bid, budget | sites |
| EvaDav | site and zone | name, format, countries, budget | zones |
| RichAds | site | name, format, countries, devices, bid, budget | sites |
| BidVertiser | campaign | name, format, devices, bid, budget | sites, once an hour |
| TrafficShop | zone | name, format, countries, bid | sites |
| EroAdvertising | zone | name, format | zones |
| MyBid | site | name, format, countries, bid, budget | sites |
| RollerAds | zone | name, format, countries, devices, bid, budget | sites, zones |
| Galaksion | zone | name, format, countries, devices, bid, budget | zones |
| PropellerAds | zone | name, countries, bid, budget | zones |
| Adcash | zone | name, format, countries | zones |
| ClickAdilla, Onclicka | site | name, format, bid, budget | zones, once you allow it |
| TwinRed | site | name, format, bid, budget | nothing |
| AdsCompass | site | name, format, countries, devices, bid, budget | sites |
| Clickaine | site | name, format, countries, bid, budget | sites |
| Yeesshh | site and zone | name, budget | sites, zones |
| EZmob | site and zone | name, budget | sites, zones |
| TrafficHunt | site | name, format, countries, bid, budget | sites |

A campaign that lists what to allow rather than what to block is left as it is
everywhere but at ClickAdilla and Onclicka, whose API doesn't tell the two apart.
What else to know of each:

- **ExoClick, TrafficFactory** — a token works for a year. ExoClick blocks a
  site by its domain, which the preset's link passes (`{src_hostname}`). A
  source made before that passes `{site_id}`, a number ExoClick can't block: its
  zones are blocked as ever, a site's block comes back **Not blocked on the
  network**. To block its sites too, change the site's token in the source's
  editor to `{src_hostname}` and paste the new link into its campaigns. A
  campaign that takes every zone and keeps some with a price of their own is
  left alone.
- **Adnium, AdZumo** — sites are blocked one call for each site on each
  campaign, so a long selection takes minutes. They say a site is excluded only
  beside its traffic of the last 30 days: one excluded in their panel shows here
  if it sent something in those days, and a block stays **Blocked** once its
  traffic has stopped. Their white and black lists can't be read through the
  API: a site on such a list doesn't show here.
- **AdZumo** answers only the addresses it was told of: before you connect, add
  the server's IP address — the IPv4 and, if the server has one, the IPv6 — to
  the whitelist beside the key (AdZumo → your profile → API Settings), or it
  refuses the key and every postback; do it again when the site moves to another
  server.
- **PopCash** — sites are blocked on each campaign's own list. The blacklist for
  the whole account stays yours to keep in its panel: RateGuru neither reads it
  nor changes it, so a site you put there doesn't show as blocked here.
- **TrafficStars** — its ad spots count as zones here. It blocks on RON campaigns
  alone: a campaign with a whitelist of sites or spots, or one on Prime or
  members area traffic, is left as it is. A campaign paid by the action has no
  bid to show. Spend and paid impressions come by ad spot, so a site's row shows
  no paid impressions. Its rules list "free site promotion" as a reason to
  reject a campaign: ask its manager before you pay in.
- **Kadam** — a block takes 10–15 minutes to work there, so a few clicks may
  still come. A campaign's bid shows only while it is one for every country.
- **TrafficJunky** — a campaign lists the sources it buys, so take a bad one out
  of that list in its panel. A day is shared out among the campaign's clicks by
  the bid each one carries, or evenly when one carries none: what a site or a
  spot cost here is an estimate. Give spots you want to compare to the cent a
  campaign each.
- **JuicyAds** — popunder campaigns only; block a bad site by its ID in its
  panel. Keep banners and native ads in a source of their own with the API
  unconnected and Spend → **The price in each click**: in the popunders' source
  their clicks would cost nothing. A banner campaign bought by the thousand
  impressions passes the price of one impression, so type its spend in.
- **TrafficHaus** — it publishes neither the tokens of its links nor its postback
  address, so ask your account manager; without a campaign token end each
  campaign's own link with `&campaign=` and its ID, or its spend is never read.
  A day is shared out evenly among the campaign's clicks: every site of a
  campaign shows the same cost per click, whatever it really cost. Its API
  doesn't document its answers. If Connect says that the network answered in a
  way RateGuru doesn't understand, the key is fine and the reading isn't: tell
  the developers, and count the spend by a rate or type it in meanwhile. Its
  rules hold a site to the US law on records of performers' ages (2257): ask what
  that means for members' photos before you pay in.
- **Adsterra** — its placements count as zones here. A new token stops the one
  any other tool uses. A placement blocked through the API works without showing
  in Adsterra's own panel, by its own words, and a help page of 2023 says a
  campaign goes back to moderation when its blacklist is changed there: after the
  first block, look at the campaign's state in the panel. A campaign's bid shows
  only while it is one for every country. Its rules refuse adult content: have
  its manager's yes in writing before you pay in.
- **Mondiad** — its Zone ID is a website, a site here, and its SubID an ad zone
  of one, a zone here. What a campaign blocks through an audience made in the
  panel doesn't show here. After the first block through the API, look at the
  campaign's state in the panel: it should run on as it did. A campaign shown
  everywhere but in a few countries has none to show. Paid impressions come by
  site, so a zone's row shows none.
- **ReachEffect** — its sources are sites here. It keeps what a campaign blocks
  in lists under Filters: RateGuru makes one for each campaign it blocks on,
  "RateGuru campaign 445071 …", and changes no list that other campaigns share —
  a source on a shared list stays **Blocked · unblock failed** until you take it
  off there. Which time zone the network's days are in isn't published: RateGuru
  expects Amsterdam's, and refuses to connect, saying the network answered in a
  way it doesn't understand, if the network says another. A campaign's bid shows
  only while all its ads bid alike.
- **AdOperator** — its subids are sites here. Its help says an account that has
  spent less than $3,000 there has limited access to the API, without saying to
  what. If the campaigns or their lists are closed to it, the spend is still
  read, the editor says "The network refused the change", the campaigns' fields
  stay **Not read yet**, and sites are blocked by hand in AdOperator's panel. Its
  rules refuse explicit content: have its manager's yes in writing too.
- **Clickadu** — it limits its calls, so it is asked once an hour: a new campaign
  is named and its spend comes within the hour. Its Dashboard shows the same days
  once you choose UTC there in place of EST. Zones are blocked on every format but
  banners, and not while a campaign is on its test run: press **Push again** once
  it is over. A source made from the preset before counts a click's cost per
  thousand; Clickadu passes the price of one impression, so set its cost unit to
  a click.
- **HilltopAds** — it takes up to an hour to act on a block: clicks of a blocked
  zone may come until then. For the same reason a zone you let back in in its own
  panel stays **Blocked** here until you unblock it here too. On a campaign paid by the action take
  `&price={value}` out of the postback address, or it is billed by the value
  sent. An adults-only site goes through its non-mainstream channels.
- **Push.House** — it blocks through an **audience**: make one with a black list
  in its panel (Audiences) and choose it in every campaign before you block
  anything from here; a campaign without one says so on its block. Campaigns that
  share an audience share its sites, so give each its own unless you mean to. The
  black list of the whole account, on its profile page, doesn't show here. Its
  reports count days in UTC+3 unless you choose UTC. Its pages say two things
  about adult sites: ask before you pay in.
- **Youtarget** — RateGuru keeps a list of its own for each campaign in Youtarget
  → Filters, "Campaign 555: blocked by RateGuru", and adds to no list of yours.
  Unblocking a zone you put on a list there takes it off that list, for every
  campaign linked to it; the last zone of a list unlinks it from this campaign
  alone. Its reports count days in UTC+3 unless you choose UTC. A
  token stops working when the account's password is changed: make a new one and
  enter it with **Reconnect**. Make every campaign in the Adult category, which
  can't be changed later: for adult pages in any other, Youtarget blocks the
  account and keeps its balance.
- **AdMaven** — a source is a site here and a sub-source a zone: blocking the
  source takes all of its sub-sources. The Global Blocked list of the account
  stays yours to keep in its panel, and a source on it doesn't show as blocked
  here. Its terms ban "sexually explicit" content while its help recommends adult
  offers: get its manager's word on the site before you pay in.
- **Adexium** — its account manager has to turn API access on before you can make
  a key, and has to be told the server's IP address, the IPv4 and, if the server
  has one, the IPv6; do that again when the site moves to another server. Give
  the key all three rights it names — without `campaigns:write` every block comes
  back refused — and no expiry. A site here is a site together with its
  placement, "EQL839159017": to block the whole site, put its first six
  characters on the campaign's list in Adexium's panel. A Telegram bot campaign
  has no such list. Its terms prohibit pornographic materials while its help
  allows adult ones on adult placements: get its manager's word before you pay in.
- **EvaDav** — its manager gives the API key. What it calls a zone is a site here,
  and what it calls a source is a zone: choose zones as the level to block. It
  keeps blocked sources in audiences, which campaigns name as black lists. With
  a campaign's first block RateGuru makes an audience for it, named with the
  site's name and the campaign's number, and adds it to the ones the campaign
  names already: leave it there, and attach it to no other campaign, which would
  block all it holds. **Unblock** takes a source off every audience the
  campaign blocks by, one shared with other campaigns included. Its rules
  prohibit any material with nudity: get the manager's word on the site in
  writing before you pay in.
- **RichAds** — its manager or support sets the API up. A campaign with a target CPA
  has its sites chosen by RichAds, which refuses any block there: block on
  campaigns with a bid of your own. A popunder's click carries no price, so its
  spend is known only with the API connected. Its terms forbid pornographic
  material, and its rules ask an adult product for age verification: get the
  manager's word before you pay in.
- **BidVertiser** — it gives one report an hour, so today's spend is read every
  other hour, and every third while the days before you connected are caught up.
  A day is shared out among the campaign's clicks by the bid each one carries;
  a source you gave a bid of its own in its panel cost another price than it
  shows here. It takes one call an hour about each campaign's blacklist, so
  RateGuru reads the list and sends it back changed an hour later: a block or an
  unblock is there within about two hours, **Blocking…** until then, its tip
  saying by when at the latest; several made meanwhile go together. What is put on
  that list in BidVertiser's panel in those two hours can be lost, by you or by
  its Auto Optimization: while a block waits, block here instead, and let either
  RateGuru or Auto Optimization blacklist, not both. Check it on a small campaign
  first (below). Explicit pages may be
  advertised only by its adult popunder and direct campaigns; elsewhere they
  can cost you a fine.
- **TrafficShop** — it counts a site by a number and blocks it by its domain, so
  the link passes both: the domain is the site here, the number its zone. It
  blocks through black lists you make in its panel and attach to a campaign;
  RateGuru adds to a list and can't attach one. Make one list, attach it to every
  campaign you buy, and a block reaches them all; a campaign without a list says
  so under the block. A list shared by several campaigns changes for each of
  them. It doesn't say where its API key is made: ask your account manager.
- **EroAdvertising** — choose US dollars when you sign up: an account in euros
  can't be connected. Its account manager gives the API hash. The first Connect is
  refused, and EroAdvertising emails you how to allow the server's address: do
  that and connect again, and once more when the site moves to another server. It
  takes 100 calls an hour, so today's spend is read every other hour, and block
  what you block in one go: a block for twenty campaigns is a fifth of them. Its
  ad spaces count as zones here and are blocked by a filter RateGuru makes for
  each campaign, named after the site; your own filters stay as they are, unless
  you unblock here a space that one of them blocks for the campaign. A CPM
  campaign lists the ad spaces it buys: take a bad one out there.
- **MyBid** — its sources are the sites here. Give the API key the longest life
  when you make it, **6 months**: the site counts its last day by that, and with
  a shorter one MyBid refuses the key before you are warned; make a new one and
  **Reconnect** in time. A campaign with a white list is left as it is. The bid
  of a banner, native or video campaign is typed in, since MyBid doesn't say if
  it is for a click or a thousand impressions.
- **RollerAds** — it refuses adult sites, and its terms let it keep the balance
  after a breach: for a site without them only. Its account manager gives the
  token; the panel doesn't. Its feeds are sites here. Spend and paid impressions
  come by zone, so a feed's row shows no paid impressions. After the first block
  through the API, look at the campaign's state in the panel: it should run on as
  it did. Should a site or zone you unblock stay **Blocked · unblock failed**,
  take it off in the panel.
- **Galaksion** — it refuses adult sites: for a site without them only. Use an API
  key made in your account, not the token a login gives, which ends the next
  time anyone signs in. Its days are taken for UTC ones, which it writes nowhere:
  compare a day's spend with its panel before you trust it, and tell the
  developers if the panel's day starts at another hour. After the first block
  through the API, look at the campaign in the panel: its targeting should be as
  it was. A campaign's bid shows only while it is one for every country.
- **PropellerAds** — it refuses adult sites and any nudity: for a site without
  them only. Its blog says the API is open to accounts that have spent or paid in
  $1,000 or more: if your profile there makes no token, ask its support. Its
  panel shows days in EST; choose UTC there to compare a day with this page. A
  zone blocked takes its subzones with it, and a subzone blocked in its panel
  doesn't show here. A campaign's bid shows only while it is one for every
  country.
- **Adcash** — for a site without adult content only: it is closing its adult
  traffic, and moves its adult publishers to another platform. Choose US dollars
  as you open the account: one in euros is refused. It asks for two tokens, the
  Reporting API's and the Client API's, both switched on under API Tokens. Its
  days are Paris ones. The link passes the zone's number alone (`[mzone]`): with
  `[zone]` in its place no spend would find its clicks. Blocked zones go into a
  zone list Adcash makes by itself, "Client API…": leave it to RateGuru. A zone
  excluded in one country alone doesn't show as blocked here.
- **ClickAdilla, Onclicka** — two brands of one platform, each with an account,
  an API token and a postback token of its own. A read-only API token is enough to
  read; to block, give it full access. Spots, zones here, are blocked through the
  API once you allow it: the source's editor → Blocking, beside the API, **Let
  RateGuru replace ClickAdilla's block lists**. Its API shows no campaign's list,
  so each block and unblock sends the campaign a whole new one: the zones blocked
  or marked here, and nothing else. A spot you blocked in its panel alone comes off
  the list, so mark it here first, while the switch is off: select it in Sites &
  zones, **Block**; what is marked goes along with the first block that is sent. A
  list of spots to allow becomes one to block: while a campaign of the source has
  one, leave the switch off. RateGuru never sees what you change there later, and the next block
  undoes it. The switch is off until you turn it on, and off again once you
  disconnect the API or connect another account; a new token of the same account
  keeps it. Check it on a small campaign first (below). Sites are blocked
  by hand: Statistics → Sites, choose the campaign, tick the
  sites, **Add to black list**; spots too while the switch is off, under Spots. That
  Onclicka's API works as ClickAdilla's does is likely, not certain: if Connect
  says the network answered in a way RateGuru doesn't understand, tell the
  developers. ClickAdilla lets only visitors confirmed as adults see explicit
  content; Onclicka calls its traffic mainstream on one page and sells an adult
  network's sites on another. Get the manager's word on the site before you pay
  in.
- **TwinRed** — to connect it takes the client ID and secret of an API key and the
  number of your advertiser account. Its secret is shown once. Make a tracker for
  each postback, under Manage Trackers, and enter its number as the postback's
  goal ID. A click carries no price: a day is shared out evenly among the clicks
  of a site, and without the API you type the spend in. Block a bad site in the
  panel, a campaign's or the account's Traffic Sources. It may ask for the US
  records of performers' ages (2257): ask what that means for members' photos
  before you pay in.
- **AdsCompass** — its sources are sites here. With a campaign's first block
  RateGuru makes a smart optimization list for it, named with the site's name
  and the campaign's number, and gives it to the campaign beside the lists it
  has: leave it there, and give it to no other campaign, which would block all
  it holds. That changes the campaign, once, and may send its creatives back to
  moderation: look at their state in the panel after a campaign's first block;
  later blocks change the list alone. To spare a campaign that, make the list in
  the panel before you start it: a smart one, named exactly so — "tits.guru:
  blocked in campaign 12345", with your site's name and the campaign's number —
  and cleared after 0 days, and choose it in the campaign as one to exclude. A
  campaign whose lists are switched off has them taken off with that first
  block, or it would start to block all they hold. It changes no other list,
  since other campaigns may have the same: a source on one of yours stays
  **Blocked · unblock failed** until you take it off there. A campaign whose
  lists are to allow is left as it is. Its days are taken for UTC ones, as its
  panel counts them: compare the first closed day with it. Take the postback
  address from the Tracker page of its panel, which shows it ready to copy. It
  takes adult offers with limits on how explicit they are, and its terms let it
  refuse pornography: get its manager's word before you pay in.
- **Clickaine** — its sources, the hosts an ad was shown on, are sites here, by
  number. It keeps what a campaign blocks in lists under Filters. RateGuru adds
  to one that this campaign alone uses, or makes one, "RateGuru campaign 555 …",
  and changes no filter that other campaigns use: a source on such a one stays
  **Blocked · unblock failed** until you take it off there. After the first
  block through the API, look at the campaign's state in the panel: it should
  run on as it did. A click carries no price, since Clickaine doesn't say what
  its own is the price of: spend is known only with the API connected. The bid
  of a campaign on SmartBid isn't shown. It wants an identity check before the
  first deposit.
- **Yeesshh** — connect it with a token made under Settings → API Tokens, never
  with the password. A site here is a publisher's feed and a zone one SubID of
  it, written as its blocklist has it, `1011.abc`: choose zones as the level to
  block, since a feed blocked takes all of its SubIDs. A line you put there
  without a feed, `.abc`, or a SubID switched off in one offer of a campaign,
  doesn't show here. Its days are Pacific ones. Conversions count only on a
  campaign with a goal, made in its panel. Its agreement forbids "certain
  sexually oriented materials" without saying which: get its manager's word on
  the site in writing before you pay in.
- **EZmob** — the same software as Yeesshh's: its token, its feeds and SubIDs,
  what doesn't show here of its lists, and its days are as above. Its account
  manager or support opens the API on request. Keep banners and video in a
  source of their own with the API unconnected: its report doesn't hold them,
  and their clicks would cost nothing. Its terms let it refuse "pornography,
  adult or mature content", while it sells adult campaigns: get its manager's
  word on the site in writing before you pay in.
- **TrafficHunt** — before you connect it, have its account manager put the
  server's IP address, the IPv4 and, if the server has one, the IPv6, on its
  whitelist: until then Connect fails, as if the password were wrong or the API
  down. Do that again when the site moves to another server. It has no API key,
  so it takes the account's own login and password. RateGuru keeps the
  password's MD5 alone, encrypted. That opens the whole account, its money
  included, as the password does, and a short password can be worked out from
  it: give the account a long one used nowhere else, and after changing it enter
  the new one with **Reconnect**. The preset's link names the campaign with
  `[camp_id]`, which TrafficHunt's site documents and its panel's list of tokens
  leaves out. After the first clicks, paste one into Campaigns → Check a link:
  only if it shows no campaign, type each campaign's ID into its own link in place
  of `[camp_id]`, or its spend is never read.
  Its ad spaces are sites here. Set a campaign's traffic zones to **All Zones**
  to block from here. One on **Target Zones** buys the ad spaces ticked in it
  and is left as it is: TrafficHunt puts an ad space you unblock into the
  campaign by itself, which could buy one you never chose, so untick a bad one
  in its panel. A campaign's bid shows only on All Zones. Its days are taken for
  UTC ones: compare the first closed day with its panel's Spend. It sells adult
  traffic, while its terms refuse "obscene" content without saying which: get
  its manager's word on the site in writing before you pay in.

**Checking how a network keeps its lists.** How BidVertiser, ClickAdilla and
Onclicka take a list is partly read between the lines of their documentation, so
see it for yourself, on one small campaign and before any other runs there: in a
source of its own, or with the others archived here, since a block goes to every
campaign of the source.

1. In the network's panel, block one spot on the campaign by hand — at BidVertiser
   two sources, so that the list shows how it is written — of those you can do
   without. At ClickAdilla and Onclicka, don't mark it here; then turn the switch
   on.
2. Block another here, in Sites & zones, and wait until its badge says
   **Blocked**: a minute, at BidVertiser up to two hours. Look at the campaign's
   list in the panel. At BidVertiser it must be there beside your two. At
   ClickAdilla and Onclicka it must be there, by the number this page shows for it,
   and yours gone: that is what the switch says. If yours is still there, the call
   adds to the list rather than replacing it, and an unblock from here may do
   nothing: turn the switch off and tell the developers.
3. Block one more here, and look: both of these must be there.
4. Unblock the first of them, wait until it is gone from Blocked, and look: the
   other must be left, at BidVertiser beside your two. Unblock it as well: neither
   must be there, and the campaign must run on.

If a block comes back **Not blocked on the network**, or the pane says that it
couldn't read a campaign's list, look at that list in the panel and tell the
developers what the badge's tip, or the pane, says. At BidVertiser a list that
can't be read is never written over. "The campaign's block list is full" at
ClickAdilla means a list longer than one call can carry, some three hundred spots.

**Block bots and losing sites by itself** (a source's editor → Blocking) lets
the block rule do it every 5 minutes, over each site's or zone's last 30 days:
likely bots and losing ones, as Report → Worth blocking sets them — losing only
once the worth stands on 30 accounts. Only those with a click in the last 3
days, the most spent first, up to the source's cap a day. It needs an active
source with its API connected and verified, and an API that blocks the level
chosen; the pane lists what is missing. A site you unblock stays unblocked: the
rule leaves it alone for 30 days — and so it does a site taken off every
campaign's list in the network's own panel, whoever blocked it. You can
still block either again yourself. The cap counts every block the rule
queued that UTC day, so unblocking one frees no room for another until the
next day.

The rule is gentle with traffic it can't judge yet:

- **Likely bots** needs at least 100 clicks on the site: on pop traffic a few
  dozen say too little. Then it means fewer clicks opened the page than the
  rule's share (50 %) *and* than half the source's own average — or fewer than
  the floor (5 %), whatever the average. Pop traffic opens the page far less
  often than banners: with a pop source averaging 40 %, a site is bots under 20 %; with
  banners averaging 85 %, under 42.5 %. Set the share of the average higher
  (Worth blocking → "of the source's own average") to let the rule's own 50 %
  be the line for banners. The floor is for sources half of whose average
  says nothing: one that is nearly all bots averages 3 %, and one with a
  single site is its own average — below 5 % such a site is bots anyway,
  since on pop prices it can't pay back whoever clicks. Set it in Worth
  blocking ("whatever the average"), or per source; 0 turns it off. The
  site's badge says when the floor was the line.
- **Losing** waits 3 days after a site's first click in the last 30 days,
  so its accounts can arrive; until then such a site shows "Judged from …"
  under Below the line. The report counts those days the same way whatever
  period it shows, so a site losing for weeks isn't "new" on Yesterday.
  Where the click's campaign — else the source — has a target price of an
  account, a site is judged once it has spent twice that target (a $0.60
  target: from $1.20); without one, from $2 spent or 200 clicks. The badge on
  a site says which applied.
- **Weak start** needs at least 1,000 clicks on the site: on pop traffic a
  few hundred bring a start or two at most, too few to tell a weak site from
  an unlucky one. Then it means, of those who opened the page, the game
  started below 60 % as often as on the source. A settings row still on the
  old 60 clicks moved to 1,000; a number you chose, and a source's own, stay.
- Weak starts and bots wait for neither. A weak start is judged whenever the
  money can't judge a site yet — it hasn't cost enough, or the value of an
  account isn't measured (it needs 30 confirmed accounts across the site,
  which on pop traffic can take months) — however much the site has cost by
  then. Its badge says how often those who opened the page started the game
  there, against the source.
- **Low reach** — paid impressions that mostly never arrive (Impressions that
  never arrive, below) — is only shown and counted in Worth blocking: the
  rule never blocks a site for it, and it never hides the rule's own verdict.

Each network can keep the general rule or set **Own thresholds for this
source** in its editor → Blocking: any field left empty keeps the general
value shown in it, and **General rule** empties them all when you save.
Switch back to **Own thresholds for this source** before saving and they come
back as they were. They are saved with the source. Worth blocking names the sources with thresholds of their own,
and How blocking works on the pane shows the values that apply, marking the
source's own, with its average over the last 30 days.

The Blocking pane shows what the source has blocked or marked now — sites and zones, by
hand, by the rule and in the network's panel — and the rule's blocks today
against the cap, and when the rule last ran. With an API connected it shows
where the blocks it sent stand (on the network's list, on some campaigns'
lists only — neither on the list nor failed — waiting, failed, taken off in
the network's panel, coming off); without one only how many are marked here,
since RateGuru can't read the network's own blacklist. The badges in Sites &
zones and the lines of Logs → Blocks say the same: a batch some campaigns
took and others refused is **Partly done** there. When the last read of
the campaigns' block lists failed, the pane says whose list, when and why —
"Couldn't read EU popunder's block list at 17 Nov 12:00: …" — until a read
goes through, and says nothing of it while the API is disconnected. **See
blocked in Sites & zones** and **Open the blocks log** open the list and
Logs → Blocks for the source in a new tab. The Blocked segment of Sites & zones
lists every block in force, whatever the period: one that sent no click in it
shows with no figures. **Active**, next to All, lists every site or zone not
blocked, whatever its segment.

## Campaigns by goal

A confirmed account isn't what every campaign is bought for: one may bring
readers, another players who finish a game. **Campaigns by goal**, at the foot
of Campaigns, says for each campaign, banner and link how many of the people it
brought reached a goal, the share they are, and what one of them cost.

- **Goal** is what every campaign is judged by: any goal of Analytics →
  Funnels, or **Each campaign's own**. **Beside it** puts another goal next to
  the first.
- A campaign's own goal is chosen in its panel, under **Goal**. Without one it
  is a confirmed account. Each change is a line of its History.
- **Postback** says whether the campaign's network is told of that goal: **Told
  of it**; **The game's goal**, when all it is told of is whatever goal each
  game has; or **Not told**. **Tell the network…** opens the network's
  postbacks with one for this goal and campaign begun, off until you switch it
  on and save. Under it, why nothing is sent for now: the source is paused or
  ended, or all postbacks are off.
- **Reached** counts so far, with how many still have time under it. **Share**
  is of those whose time for the goal is over: "Too early" while everyone still
  has time, "—" of fewer than 30 people. **Cost of one** is all that was spent
  on the campaign in the period by how many reached the goal.
- The rows are the campaigns of the stage chosen above that had a visit or a
  price in the period, the most spent on first, and in All the banners and links
  too. The filters at the top of the page narrow them.
- People are counted here, each once, by the click they came by when they
  started; the other tables count visits, so the two differ a little.
- Goals are counted over 93 days at most. Counting takes a few seconds on a busy
  month, and what was counted is then kept for 10 minutes; **Refresh** counts it
  now. Visits and Spend are always those of this moment.

A goal's name opens it in Analytics, over the same days. A goal a campaign has
can't be deleted or stop being one: archive it, and it goes on counting for
those campaigns without being offered to others.

## Period

The period picker in the header — the same as a game's Analytics tab and
Growth → Analytics have — offers Today, Yesterday, the last 7, 30 or 90 days,
This month (from the 1st up to today), Last month (the whole of it) and All
time beside a calendar: click the first day of a range, then the last, and the
period is taken at once, with no Apply. All time starts on the day of the
first recorded visit, and goes back no further than visits are kept; the days
beside the period's name say what it covers. Days before the oldest day visits
are kept (400 days) can't be picked. Days are each network's own. The period is
always kept in the page's address (`period`, Last 30 days too, or `from` and
`to` for a range); a range in an address that ends after today, runs backwards
or starts before the oldest kept day opens the last 30 days instead. An
address that names no period opens the period you last chose on this page, and
the last 30 days once that is a range older than visits are kept. Each tab's
link names the period on screen, so a tab opened in a new browser tab shows
that period even if another browser tab has chosen a different one since. A
game's Analytics links here with its own period and device.

## Impressions that never arrive

A pop network such as PopAds bills every impression it shows, yet an
impression becomes a visit only once the page opens: the visitor closed the
window before it loaded, the browser blocked the pop, the connection broke, or
a bot never loaded it. Those impressions are paid for and never reach
RateGuru. The network's API — or its file with an `impressions` column —
brings each day's impressions by campaign and site, whatever the source's
spend mode, so a source priced by the cost in each click has them too. Only
rows with no clicks of their own count here — no clicks column, or 0 clicks:
where a network counts clicks beside its impressions, an impression may be
only a view, never meant to arrive. ExoClick's API fills clicks whenever it
has them, so its campaigns, popunders included, show nothing here.

**Report → On the way here**, under the tiles, shows them beside RateGuru's
own way whenever the period has any: **Paid impressions (network)**,
**Reached RateGuru** with its share of them, **Opened the page** with its share
of those that reached, and **Started the game**, then a line such as "Paid,
never reached: 156 (21%) · ≈ $0.29 of the network’s $1.38". Reached counts the
visits of the day, campaign and site the network reported — its figure for a
campaign with no site counts the campaign's other visits that day — so the
visits of a site or a day the network reported nothing for count on neither
side. Never reached is the impressions less those visits, never below
nothing; its cost is an estimate, the network's amount shared evenly over its
impressions. A day is closed once the network's figures for it are final — an
API day once the sync closes it, six hours into the next day; a file's once
the day is over. The card counts the days not closed yet too and names them:
"Includes today, not closed yet: the network’s figures can lag a few minutes
behind." It follows the source, campaign, country and type of traffic chosen
and the period. Filtered by device or game the network has no such split: the
card shows only the networks' visits, opened and started, and says the
impressions are left out.

The **Country** filter lists the countries the network reported impressions in
over the period, the most first. PopAds reports them by campaign and site, so
on a country the card and the columns below are that country's impressions
against the visits located there. RateGuru places a visit by its own IP
database and the network by its own, so a country's share can differ a little
from what the network would say. A day counted from a file or a typed total
has no countries, and is left out on this filter. **Spend** keeps the network's
own figure for the whole source and each whole campaign: on a country, device,
game or campaign it says "For the whole source" or "For the whole campaign" and
works out no difference against the part on screen.

**Sites & zones** shows **Paid impr.** and **Reached** — the share of them that
became visits, with how many — for every site the network reported, sortable
like the other columns; a zone shows them only where its network reports
zones (PopAds reports sites), and any other row shows "—". Paid impressions
are counted by day, campaign, site and country, so filtered by device, city,
game or version, or on a country the network reported nothing for, both columns
show "—", no site is marked Low reach, and a note above the list says so. On a
country the columns are filled, but Low reach is still judged across all
countries: a block takes the whole site, so one country's figures do not mark
it. A site with at
least 500 paid impressions over the period's closed days, reached below 70 %
of its source's share over the same days, is marked **Low reach** and counted
in Worth blocking, its badge saying why: "Paid impressions mostly never reach
RateGuru: 41% reached against 79% for the source, over 1,200 paid impressions
of closed days". It is a hint only: the block rule never blocks a site for it.
It stands in for **Too early** and **Below the line**, never for a verdict of
the rule: a site the rule calls bots, losing or a weak start keeps that badge,
and a losing site still waiting keeps **Judged from …**. It stands in for
**Profitable** only where the site's spend counts the visits that came and not
what the network billed: priced by the cost in each click, its ROI looks
better than the network's bill, and the hint is where that shows. Where its
spend was shared out from the network's own figure — through the API, a file
or a typed total — it already pays for the impressions that never arrived, so
a profitable site stays **Profitable**.

A site the network billed on closed days that sent no visit at all — 0 %
reached, the worst reach there is — is a row of Sites & zones too once those
days carry at least as many paid impressions as Low reach asks (500): no
visits, **Paid impr.** and **Reached** at 0 %, and always **Low reach**, never
**Profitable** on the nothing it spent through a visit, counted in Worth
blocking and in a campaign's "to block" when the network billed it through
that campaign alone. It is ticked, copied and blocked like any other site. A
zone like that is a row only in the list by zone, under its site; a site whose
clicks came with zone IDs has visits, as its zones, so it is no such row. One
with fewer impressions stays out of the list, its impressions in On the way
here's totals all the same — and so does every such site of a source none of
whose impressions reached RateGuru on those days, as when its tracking link
lacks the site macro: with nothing reached to compare with, Low reach says
nothing there. **Hide under** never hides a Low
reach row, a row without a single click included: its paid impressions judge
it, not its clicks. Sorted by **Reached**, those that reached nothing come
first upwards and last downwards, before the rows the network reported no
impressions for; by spend they come last, having spent nothing through a
visit.

**Spend → Day by day** shows each day's **Impressions** and how many
**Reached** RateGuru, with their share, for the source chosen.

## Sign-ups that never confirm

Report → **How accounts come** follows paid traffic from the click to a
confirmed account. An email sign-up has 7 days to confirm; after that it is
removed with everything it did — **Never confirmed** — and inside them it is
**Still waiting**. Google and Facebook confirm at once.

**Sign-ups and confirmation**, under it, shows every sign-up on the filters,
unpaid traffic too, split by source (unpaid traffic by its channel), campaign,
site, zone, country, device, sign-up method or where they signed up: signed up,
confirmed, never confirmed, still waiting, and how soon after signing up the
confirmed ones confirmed. Its **Of it paid traffic** row is How accounts
come's figures. Many email sign-ups with few confirmations from one zone or
country usually means bots: **Find in Sites & zones** opens a network's zone
in the list where it is blocked.

Two more columns of **Sites & zones** say how much of a place looks like no
person at all:

- **Flagged** — the share of its visits with any sign of a bot that RateGuru
  records on every click: a crawler or link preview, a prefetch, a headless
  browser, a request without the headers every browser sends, a burst of
  clicks from one address, an address on a hosting, cloud or VPN provider's
  network (see Networks below), a page not opened as one (fetched by a
  script, loaded as an image or inside another site's frame), or Client
  Hints that name another browser, system or device than its User-Agent
  does. Hovering a share lists which, with how many. Most
  bots on pop traffic look like ordinary browsers, so a low share clears
  nothing; a high one is worth a look.
- **Repeat address** — the share of its visits, of those whose address is
  still on record (a visit's details are kept 90 days; only a hash of the
  address, never the address), that came from an address the same place sent
  another visit from too. Mobile networks put many people behind one address,
  so compare places of one source and device: a place far above the others
  sends the same few machines again and again, and one at almost none may
  rotate proxies for every visit.

Both sort like the other columns. The share under **Started** — of those who
opened the page, how many started the game — is the one that tells bots from
people best on pop traffic so far.

The columns sort by their figures; to cut the list by a share instead, use
**Where … below / above … %** above it: pick the share — Reached (of paid
impressions), Opened (of visits), Started (of opened), Finished (of started),
Accounts (of finished), Flagged, Repeat address — and a percent, and only the
rows on that side of it stay, in the counts of the segments too. With **Hide
under 1,000 clicks** and *Started (of opened) below 2 %*, say, the list is the
big places where almost nobody starts. A row with nothing to take that share
of — no visit opened the page, for Started — is on neither side, and a share
that reads exactly the percent (2.00% against 2) is on neither side either:
shares show, and are compared, to a hundredth of a percent. Accounts shows its
share of finished only until a post is published there; the filter uses that
share all the same. **Find in Sites & zones** clears the share filter, so the
row it opens always shows. The filter is kept in the page's address, like the
rest, and when it leaves nothing the list says so rather than that no network
sent a click.

**Cost / start** and **Cost / finish** — the spend over the games started and
over those finished — stand beside Cost / visit and Cost / account in the tree,
in Sites & zones and in Campaigns. A start and a finish come far more often
than an account, so they rank places and campaigns by live, interested traffic
long before accounts can: a finish is five deliberate answers, which an
accidental tap on a popunder never gives. A place that spent and never got a
start shows “—”, and pointing at it says what it spent; it sorts as the
dearest, the more it spent the dearer, and one that spent nothing and started
nothing sorts last. **Where** takes them too, in dollars: pick *Cost / start*
or *Cost / finish*, above or below, and an amount — the field shows the
average of the list (every row past the clicks threshold) to measure against.
With **Hide under 1,000 clicks** and *Cost / finish above* twice the average,
the list is the big places to block; *below* half of it, the ones to keep. A
place that spent and never got there is above every amount and below none;
amounts compare to a hundredth of a cent, as the columns show them. Switching
between a share and a cost empties the field. **Clear filters**, beside the
filters while any is set, drops the search, the clicks threshold, the share or
cost and the segment at once; ticked rows stay ticked.

## Networks

RateGuru names the network every click comes from — its ASN, never the
address — with DB-IP's free ASN database, kept current by itself the way the
IP database is (Sources → Tracking shows its build and how many networks the
lists hold). A click from a hosting, cloud or VPN provider's network — AWS,
Google Cloud, Azure, Hetzner, OVH, NordVPN and some thousand more, as
X4BNet's curated list names them — is flagged **Datacenter or VPN network**:
counted in Flagged, named in Logs and Journeys, never refused. People on
iPhones behind iCloud Private Relay come through Akamai, Cloudflare or Fastly,
which are on that list; their addresses are Apple's published Private Relay
ranges, so they are not flagged. Clicks recorded before the database came, or
while it is missing, have no network.

## Seen and used

With **Record what visitors see and do** on, the page each visitor lands on —
a paid click's page, a game, or a page of the site — reports whether it was on
screen (a popunder loads behind the window, and many are closed unseen) and
whether the visitor touched, clicked, typed or scrolled it, and checks what
about the browser contradicts what it says it is:

- **Driven by WebDriver**, **Automation tool** — navigator.webdriver, the marks
  of Phantom, Nightmare, Selenium, Playwright or Cypress, or BotD (an open
  library bundled with the site, which calls no one) naming a bot;
- **Inside another site's frame** — the landing page loaded inside another
  page, often a hidden one;
- **Time zone not of its country** — the browser's zone none of its address's
  country's (UTC says nothing);
- **Touch not of its device**, **Impossible screen**, **System not of its
  browser** — a phone with no touch, an iPhone without its five touch points,
  no screen, a browser window larger than the screen (zooming the page out
  doesn't count), the 800 × 600 page automation opens, Windows in the
  User-Agent on a Linux machine;
- **Software graphics** — drawn without a graphics card, as on servers;
- **Input while hidden**, **Scripted input** — a touch while the page was
  hidden, or clicks, touches or scrolls a script made where nobody made any
  (typed keys don't count: password managers fill fields that way).

None of them alone proves a bot — a VPN moves an address, a privacy browser
hides its zone — so they are counted, not acted on. Logs → Clicks and
Journeys show **seen**, **engaged** and each finding on a visit, and under
them **Facts the page measured**: whether the visit looks like a person's,
then what the page reported — on screen when it began, how long until it was
and until it loaded, how fast it came (the first byte, the first paint and the
largest: what it was, which host its file came from, when the file began and
finished loading and, where that host allows it, connecting and its answer),
its slowest response to a touch, click or key (on which element, and how long
waiting for the page, its handlers and drawing took), how long on screen, the
first input and how many, the
time zone, languages, system, screen and window, touch points, cores and
memory, graphics, WebDriver, automation marks, BotD and a frame. Kept 90
days, as a visit's details are; a journey shows them for each of its visits.

**On the way here** adds two steps between opening the page and starting the
game: **Seen on screen** and **Touched, clicked, typed or scrolled**, each
of the visits whose page reported what it measured. They show wherever a
page reported on the filters.

In **Sites & zones**, **Columns → Quality: who the visitors were** swaps the
money for what each place's visitors were:

- **Seen**, **Used** — of its visits whose page reported, the share on
  screen, and the share whose visitor touched, clicked, typed or scrolled it;
- **Human-like** — of the same, the share that looks like a person's: the page seen and
  used, no sign that is enough by itself (a crawler, a headless or automated
  browser, a datacenter or VPN network, a page not opened as one or inside a
  frame), and at most one sign that counts only together with another;
- **Flagged**, as in the money columns; **Datacenter**; **Automated** —
  WebDriver, an automation tool, BotD or a headless browser; **Mismatch** —
  any sign that counts only together (time zone, touch, screen, graphics,
  system, hints, input while hidden, scripted input); **Repeat address**.

**Datacenter**, **Automated** and **Mismatch** are shares of every visit:
they are read off the request as much as off the page's report. Each sorts,
and **Where** keeps the places whose share is above or below a percent —
Human-like below 5 %, say. A place none of whose pages reported shows “—”
for Seen, Used and Human-like, and is on neither side of such a filter:
visits recorded before pages measured, or whose report never came, are not
counted as unseen. A block rule built on them comes once a week or two of
data shows where the line falls.

## Logs

Logs → Clicks, Milestones and Postbacks (in a postback's path too) name each
row's visitor by its journey ID, `visitor_` and the first 8 characters of its
visitor ID, a link that opens every step of that visitor in Growth → Analytics
→ Journeys for an administrator who may open Analytics (the lookup is logged,
as every lookup is). The link names the visitor by the first 16 characters, so
it opens that visitor's journey even when another browser's ID starts the same.

A click's **Spend** in Logs → Clicks shows an amount under a cent to three
significant digits ($0.000759, not $0.0008), and hovering it says, with the
exact amounts, where the figure comes from: the price in the click, and what
was counted when that is not it — the rate you set, the campaign's price, or a
fixed price, a typed-in or CSV figure or the network's bill shared out over the
day — whether it is still an estimate, or that it is not counted (yet: a click
on a fixed price is not counted until that price is first shared out).

**What happened** in Logs → Clicks also names each sign of a bot the click
carried — crawler or link preview, prefetch, headless browser, no browser
headers, burst from one address, datacenter or VPN network, not opened as a
page, client hints not of its User-Agent — and a visit's step in Journeys says the same
("Signs of a bot: …").

## Privacy page

The visitor cookie (`rg_game_visitor`, one year, first-party) now links an ad
click to the account made from it, and is set on sign-up and sign-in while
visits are recorded. A sentence for the privacy page: "When you arrive from an
advertisement we remember, with a cookie, which ad brought you, so we can tell
the ad network whether its visitors found the site useful. We don't keep your
IP address."

**Record site visits** sets the same cookie on every page of the site it
records, keeps which site or link each visit came from, and keeps the posts a
browser opened and shared for 90 days. The site asks no consent for it, so
whether to switch it on is the owner's decision; for visitors from the EU a
year-long cookie linked to an account is a risk to weigh. Before switching it
on, add to the privacy page (Project settings → Static pages), for example:
"We count visits to this site ourselves, with a cookie of our own that lasts a
year: which site or link brought you, the pages and posts you open, and
whether you sign up and come back. We keep which posts a browser opened for
90 days and the rest of a visit for 400 days. Nothing is shared with an
analytics company, and we don't keep your IP address." — drop that last clause
once Project settings keep IP addresses (`docs/admin/project-settings.md`).

**Record what visitors see and do** (off until you switch it on, and only with
Record visits) has the page a visitor lands on measure, in their browser,
whether it was on screen and touched, and read a few facts of the browser —
its time zone, languages, system, screen and window sizes, touch points, cores
and memory, whether automation drives it, whether its graphics are drawn by
software — which the server compares with what the browser says it is. Under
the EU's ePrivacy rules reading a device that way likely needs the privacy
page to say so, and for EU visitors it is worth a lawyer's look before
switching it on. A sentence for the privacy page, added first: "On the first
page of each visit, our own script checks that a person, not a program, is
visiting. It records whether the page was shown, how long, and whether and
when it was touched, clicked, typed in or scrolled; and it reads these
settings of your browser: its time zone, languages, operating system, screen,
window and pixel size, number of touch points, processor cores and memory,
how many plugins it lists, whether its graphics are drawn by a graphics card,
whether it is inside another site's page, and whether automation software
controls it. It also times how fast the page came and how quickly it answered
a tap, click or key, noting which part of the page that was (never what you
typed). We keep this with the visit — the details for 90 days — and use it
only to tell real visits from automated ones, to stop paying for fake traffic,
and to make the site faster. It is never shared or sold, and never used to
recognise you on other sites." Nothing goes to another company: the check runs in the site's own
script and reports to the site. Those settings together could help tell one
browser from another, which is why the sentence names them all rather than
promising there is no fingerprint.
