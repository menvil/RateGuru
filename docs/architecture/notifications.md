# Notifications on the site

What a member's bell tells them of, who is told, and how it keeps from
becoming noise. How an open page hears of a notice at once is
`docs/architecture/live-updates.md`; pushes to a browser are another thing,
`docs/architecture/push.md`.

## Who is told of what

| what happened | who is told | notice |
|---|---|---|
| A comment, or a reply to somebody else's comment, on a post | the post's author | `PostCommentedNotification` |
| A reply to a comment | the comment's author | `CommentRepliedNotification` (`comment_replied`) |
| — and everyone who replied there before | | `CommentRepliedNotification` (`discussion_replied`) |
| A post approved, or not let through | its author | `PostApprovedNotification`, `PostRejectedNotification` |
| A video or a GIF processed, or not | the post's author | `VideoPostProcessedNotification` |
| A followed author's post published | their followers who want to know | `FollowedAuthorPostedNotification` |
| Votes for a member's posts and comments, new followers | the member, once a day | `ActivitySummaryNotification` |
| Levels, medals, quests, challenges, titles | the member | `docs/architecture/engagement.md` |

Nobody is told of what they did themselves, and nobody twice of one thing: a
post's author whose own comment is answered under their post hears of the
answer alone, and one who replied before under somebody else's comment on
their own post hears of a comment on the post alone.

A rejected post's notice does not say why: the moderator's reason is a note
among the staff.

## One unread notice for what belongs together

Comments on one post, and replies under one comment, are one notice for as
long as it is not read: "Ann and 4 others commented on your post". It names
whoever came last, counts the other people once each, leads to the newest
comment, and moves to the top. Read, it stays as it is, and the next comment
starts another. The badge counts notices, so it does not climb with a lively
discussion. Those who only replied before are told of the last reply, without
the count.

`LifecycleSafeDatabaseNotifier::sendTogether()` does it under the recipient's
lock. The payload carries what belongs together (`together`, such as
`comments:15`) and the ids of the others (`others`); the notice not read yet
is replaced by the new one **under the same id**, so a page that still lists
the old one opens and marks the right thing. An account deleted meanwhile
takes the notice that names it along
(`docs/architecture/user-lifecycle.md`); as one of the others it is only a
number.

Two comments of the same moment may be told of in either order: once a member
was told of one, an earlier one there is not told of any more, so the notice
leads to the newest.

A reply is told in the background (`TellOfReplyJob`), once everything around
it is committed: a discussion may have many people in it, and telling them
locks their rows. The job is safe to repeat.

## The evening's summary

A vote or a follower is not worth a notice each: they are told once a day, in
one — "12 upvotes and 3 new followers". `TellActivitySummariesAction`
(`notifications:tell-summaries`, every ten minutes) tells each member while
their evening is open: from an hour before the hour a push is sent at until
two after it, in the time zone their browser named (`DailySlot`,
`users.timezone`), so the summary is there when a push brings them. A day that
brought nothing says nothing.

- **What is counted** (`ActivitySummaryQuery`) is what is there at that
  moment: upvotes of others for the member's posts and comments, and
  followers. A vote taken back and whatever a deleted post had are not.
  Downvotes are told to nobody.
- **By when it was written**, a vote's `updated_at`: a guest's vote keeps the
  date it was cast (`created_at`) when an account takes it over days later, a
  vote from Content Studio the date it was planned for, and an upvote made of
  a downvote the downvote's.
- **On one evening.** `users.activity_told_until` keeps up to which moment a
  member's news was counted; the next evening goes on from there, so one the
  scheduler missed loses nothing. The first counts three days back, and whoever
  had news in the last three days is looked at: what came before a longer
  outage is told with the next news. Between two there are 18 hours at least,
  whatever the days of someone who moves time zones say. A vote taken back and
  given again after the evening is news again.
- **Not read yet**, it gives way to the new one, which counts both and says
  "While you were away: …", under the same id. It says no more than there is by
  then: a vote taken back and given again meanwhile is one. What the member
  switched off since is left out of it.
- It leads to the member's own profile, under the name they have now.

## Choices

Where they edit their profile (`/profile#notifications`, linked from the bell)
a member switches off what they can do without (`NoticeKind`,
`NoticeChoices`). Everything is on until then.

| switch | what stops |
|---|---|
| Comments on my posts | `PostCommentedNotification` |
| Replies to my comments | `comment_replied` |
| Replies in discussions I joined | `discussion_replied` |
| Upvotes; New followers | their part of the evening's summary |
| New posts by authors I follow | `FollowedAuthorPostedNotification` |
| Levels, medals and quests | Engagement's notices, and with them the moment a page shows (`docs/architecture/engagement.md`, "On the site") |

Told always, with no switch: a post approved or not let through, a video
processed, a challenge's prize, a change to how they sign in.

The kinds switched off are kept in `users.notices_off`; that of followed
authors in `users.notify_followed_author_posts`, by which followers are looked
for thousands at a time. Each notice asks in its `via()`
(`NoticeKind::channelsTo()`) of the member as they are saved at that moment,
so nothing is written for one switched off; an unread one written before stays
as it is. A post's author who switched one of
two overlapping kinds off hears by the other: a reply to their own comment
under their post is a comment on it once replies are off. The evening's
summary goes by the switches as they are that evening: what it leaves out is
not told on a later one.

Pushes to a browser have choices of their own, further down the same section.

## What a notice says

A row keeps a translation key and its parameters, never a sentence:
`NotificationMessage` puts it together as the bell is read, in the reader's
language, with the plural form of `message_count` where there is one. A
parameter may be a piece with a key and a count of its own, so each number in
the evening's summary takes its own form. People
are named by the name they show (`resolved_display_name`), as on their posts
and comments; a row written with a username keeps the username, never the
account's own name beside it. Names and titles sit in a `<bdi>`, to read their own way.

## Reading

- **Opening one** goes through `/notifications/{id}/open`
  (`OpenNoticeController`): read, then on to where it leads. An address, not a
  script, so it holds for a new tab too. One that is gone leads home. One that
  leads nowhere — a rejected post — is no link.
- **Mark as read**, and **Mark all as read** for everything the badge counts,
  those past the ten listed among them (`ReadNoticesAction`). The member's
  other pages follow. A notice that says more by now than the list shows is
  not read by its button: the list is drawn again, with what it says.
- **The times** ("5 minutes ago") are the server's words, so a list drawn
  over a minute ago is drawn anew as it is opened.
