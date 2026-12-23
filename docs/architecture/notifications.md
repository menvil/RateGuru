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

## What a notice says

A row keeps a translation key and its parameters, never a sentence:
`NotificationMessage` puts it together as the bell is read, in the reader's
language, with the plural form of `message_count` where there is one. People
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
