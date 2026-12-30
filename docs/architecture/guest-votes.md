# Guest votes

A guest votes without an account and sees the result at once; the vote waits
for an account, and counts once there is one that may vote. An account that
signed up with an email address and has not confirmed it yet votes the same
way. Settings → Guest votes switches the whole of it on — it is off on every
installation until an administrator does — and sets how a waiting vote looks.

## What a waiting vote is

A post vote (up or down) or an answer to a rating question that a guest, or an
unconfirmed account, cast while guest votes are on. Comment votes still ask
the voter to sign in.

- It is kept in `waiting_votes`, never in `post_votes` or `rating_votes`, and
  never counts in a post's numbers, its score or its answers' shares: nothing a
  guest or a bot does changes what anyone else sees.
- It is shown as the voter's own. A post vote's arrow sits in a dashed ring
  with a dashed `+1` or `−1` beside the score (Settings: "Mark a waiting vote
  with +1"; a screen reader is told either way). A rating answer opens the
  answers so far, as a member's does, with its ✓ and "Your pick isn't counted
  yet".
- It behaves as a member's vote does (`CastWaitingVoteAction`): the same arrow
  again changes nothing, the other arrow takes the vote back; a second answer
  to a question replaces the first. The voting limit is the members' one, a
  guest's kept by their browser (`RateLimitKey::browserAction`), and one voter
  keeps at most `GuestVoteSettings::MOST_WAITING` (200) waiting votes on
  posts still published.

## Whose it is

`WaitingVoters` decides on each request: a guest, or an account that may vote
in all but its confirmation (`WaitingVoters::accountWaits`), while the setting
is on. A member whose votes count, or an account not allowed to vote, has
none.

- A guest's votes are kept under `b:` and the hash of their browser's visitor
  cookie (`rg_game_visitor`, `GameVisitorResolver`), which the first vote gives
  the browser when it has none — anywhere on the site, not only in a game.
- An account's are kept under `u:` and its id, with `user_id` set.
- The person is told that the votes are not counted yet and how long they are
  kept, never that they are on the device: they are kept here, and the browser
  only holds the cookie that leads to them.
- Besides the browser's own limit, a guest's votes meet a generous limit for
  their network (`rate_limits.guest_vote_network`), so a script that drops
  its cookie to start afresh still meets one.
- The bar, the dialog and the taste match count only votes on posts still
  published.

## Counting them

`CountWaitingVotesOnSignIn` listens for `Registered`, `Login` and `Verified`.

- **An account that may vote** — a Google or Facebook sign-up or sign-in, a
  login to a confirmed account, an address just confirmed — has its own
  waiting votes and the browser's counted at once (`CountWaitingVotesAction`).
  Where both have one for the same post or question, the later stays. The next
  page says what came of them (a toast of its own, beside any other).
- **An email sign-up** creates the account at once, as it always has, and its
  confirmation email goes out by itself: the browser's waiting votes become
  the account's (`MoveWaitingVotesToAccountAction`) and wait for the link to be
  opened, on this device or any other. The confirmation notice says the votes
  wait for it.
- Counting a vote is casting it as the member, without the voting limit and
  never taking one back (`VotePostAction::castUnlessVoted`,
  `VoteRatingOptionAction::answerUnlessAnswered`): a post the member has voted
  on, or a question they answered, keeps their own vote. Their own post, a
  post gone and a retired option are let go too. Every waiting vote is deleted
  once counted or let go.
- What fails for one vote is reported and never stops the others, nor the
  sign-in that counts them; a failure that may pass — a deadlock, a lost
  connection — leaves the vote waiting for the next sign-in.
- **Linking Google or Facebook** to an unconfirmed account from its own
  settings, which needs the provider to prove its address, counts its waiting
  votes and the browser's then, and says so on the next page
  (`LinkSocialAccountAction`). A sign-in through such a provider links before
  it signs in: the link counts the account's votes, if any are left, and the
  sign-in's Login the browser's, telling them; taking the account back deletes
  the account's first (below).
- **An account taken back** by the owner of its address — a provider that
  proves it (`ClaimAccountWithVerifiedEmailAction`) or a password reset by
  someone not signed in to it (`ResetPasswordAction`) — has the votes waiting
  for it deleted first: whoever registered the address cast them.
- Only an account that never confirmed an address waits. A member who changed
  their address and has not confirmed the new one keeps their votes as they
  are, and cannot vote until they confirm it, as before.
- The message about what came of the votes is shown to the person who signed
  in or confirmed: never to an administrator who confirmed someone's address.

## The bar and the dialog

- **The bar** (`WaitingVotesBar`) counts the waiting votes at the bottom of
  the page — across it on a phone, centred under the feed on wider screens —
  on every page but a game's own. A guest's opens the sign-in dialog; an
  unconfirmed account's says where the link went, and resends it.
- **The first vote** brings the bar up from the bottom; it says what a message
  would ("Sign in so it counts"), so no message is shown over it. While the
  bar shows, the page's messages rise above it.
- **The dialog** opens by itself at the numbers of waiting votes Settings
  names (3 and 10 by default), once each a session, or only from the bar —
  in sign-up instead of sign-in for a browser no account has used while the
  project offers that (`guest_actions_open_sign_up`), as for any guest action.
  Above its usual sign-in it lists the latest votes (`WaitingVotesSummary`) and
  — when Settings keeps it on — the taste match: how often the waiting votes
  agree with most voters, from the third vote that counts on (`TasteMatch`: a
  vote agrees when nothing on the post, or in the question, has more votes than
  its choice; a tie agrees, and the text says so — "the most popular, or tied
  for it". A vote nobody else has voted beside yet counts neither way, nor
  toward the three: "vote on 2 more" waits for votes that can be compared).
- On a phone, upright or on its side, the sign-in dialog comes up from the
  bottom as a sheet, whatever opened it (`docs/dev/auth-modal.md`).

## Analytics

- A waiting vote counts on the visit of the browser it was cast from as a
  member's vote does (`RecordUserActivityAction::waitingVoteQuietly`): the
  visit's votes, its row of the post — with the moment it was cast, which
  outlives the waiting vote —, the day read again. Counting it later
  records the member's day without counting it on a visit a second time.
- The dialog opened from the bar or by itself is opened by
  `AuthTrigger::WaitingVotes`, "The votes waiting for an account", in the
  registration funnel's openers.
- A game that sent a guest, or an unconfirmed account, on to a post or the
  feed credits nothing when they vote: a click is no proof of a person, as a
  bot clicks too. Their waiting vote or answer is credited when it counts —
  the account confirmed, or a confirmed member signed in in that browser
  (`CreditGameSiteActivityAction::waitingVotesCounted()`, called by
  `CountWaitingVotesAction`) — by when it was cast, as a member's would have
  been then: Voted on the post, Rated the post and Voted in the feed, the
  flow's goal, and on the play's visit the milestone's worth and its postback,
  all marked at the counting. When a vote was cast is its `updated_at`: a vote
  taken over by an account waits from then on (`created_at`), but was not cast
  then. The post vote it becomes is dated then too, so a member's later votes
  in the feed never count it as cast after the game. A vote goes to the
  person's latest play that sent them on within the 30 minutes before it was
  cast, and with none gets no credit. That play may be the account's own, from
  any device, or a guest play of any browser whose votes count in the same
  batch: each vote keeps the browser it was cast in, so an address confirmed
  on another device still credits it. Votes from two browsers merged into one
  account go to one play, as a member's would. An answer to a rating is dated
  when it was given too.
- The registration funnel (Analytics → Site engagement) shows, beside its
  steps, the people who voted — on a post or a rating question — and the
  people who signed up having voted ("Voted", "Had voted").

## Retention

`votes:purge-waiting` (daily) deletes a guest's waiting votes after the days
Settings keeps them (7 by default, 1 to 30), and an account's a day after an
account that never confirmed would have gone itself — counted from when they
began to wait for the account, so a guest's votes taken over at sign-up wait
the account's whole week. The purge of an
unconfirmed account, and the anonymisation of an account, delete its waiting
votes explicitly (`docs/architecture/user-lifecycle.md`).
