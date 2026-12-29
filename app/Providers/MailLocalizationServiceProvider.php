<?php

namespace App\Providers;

use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use App\Queries\Users\UnconfirmedAccountsQuery;
use App\Support\Locale\LocalNumber;
use App\Support\Notifications\MailAddressee;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mime\Address;

/**
 * The two emails Laravel sends on our behalf, written in our words.
 *
 * Out of the box these render the framework's own English sentences, and the
 * only way to translate them is to put those sentences into lang/{locale}.json
 * as KEYS — "Please click the button below to verify your email address." and
 * so on. That is fragile in a way that bites quietly: the key is prose owned by
 * a dependency, so a Laravel upgrade that rewords a line silently drops the
 * translation and the email reverts to English with nothing failing.
 *
 * So both are built here instead, from lang/{locale}/mail.php with keys we own.
 * The upgrade risk goes away, the subject line becomes ours rather than
 * "Verify Email Address", and every string a recipient can read lives in one
 * file per language — which is what makes the translation-parity guard able to
 * prove a new language is actually complete.
 *
 * The locale is not chosen here. NotificationSender has already wrapped this
 * render in withLocale() for the recipient's preference, so __() resolves in
 * their language; see User::preferredLocale().
 */
final class MailLocalizationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The default sender goes out under the project's name: APP_NAME is the deployment's, set once on the server. A message naming its own sender keeps it.
        Event::listen(MessageSending::class, function (MessageSending $event): void {
            $senders = $event->message->getFrom();

            if ($senders !== []) {
                $event->message->from(...array_map(
                    fn (Address $sender): Address => $sender->getAddress() === config('mail.from.address') && $sender->getName() === config('mail.from.name')
                        ? new Address($sender->getAddress(), site_name())
                        : $sender,
                    $senders,
                ));
            }
        });

        VerifyEmail::toMailUsing(function (object $notifiable, string $url): MailMessage {
            $mail = (new MailMessage)
                ->subject(__('mail.verify.subject'))
                ->greeting(MailAddressee::greetingFor($notifiable))
                ->line(__('mail.verify.line'))
                ->action(__('mail.verify.action'), $url);

            // Only to an account the cleanup of unconfirmed accounts removes:
            // one that confirmed an address before and has changed it is not.
            if ($notifiable instanceof User && app(UnconfirmedAccountsQuery::class)->isUnconfirmed($notifiable)) {
                $mail->line(__('mail.verify.expires', ['days' => LocalNumber::format(UnconfirmedAccountsQuery::GRACE_DAYS)]));
            }

            return $mail
                ->line(__('mail.verify.ignore'))
                ->salutation(__('mail.salutation', ['app' => app(ProjectSettingsManager::class)->current()->siteName()]));
        });

        ResetPassword::toMailUsing(function (object $notifiable, string $token): MailMessage {
            // An account made through Google or Facebook has no password to reset: whatever button asked for the link, its letter is about setting the first one.
            $first = $notifiable instanceof User && ! $notifiable->hasPassword();
            $text = $first ? 'mail.set_password' : 'mail.reset';

            return (new MailMessage)
                ->subject(__("{$text}.subject"))
                ->greeting(MailAddressee::greetingFor($notifiable))
                ->line(__("{$text}.line"))
                ->action(__("{$text}.action"), self::resetUrl($token, $notifiable, $first))
                ->line(__("{$text}.expire", [
                    'count' => LocalNumber::format((int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire')),
                ]))
                ->line(__('mail.reset.ignore'))
                ->salutation(__('mail.salutation', ['app' => app(ProjectSettingsManager::class)->current()->siteName()]));
        });
    }

    /**
     * Byte-for-byte the URL Laravel's own notification builds — route(..., false)
     * wrapped in url() — so replacing the template changes the wording and
     * nothing about where the link goes. A first password's link says so, for
     * the page it opens to speak of setting one too (reset-password.blade.php).
     */
    private static function resetUrl(string $token, object $notifiable, bool $first): string
    {
        return url(route('password.reset', [
            'token' => $token,
            'email' => $notifiable->getEmailForPasswordReset(),
            ...($first ? [ResetPasswordRequest::FIRST_FIELD => 1] : []),
        ], false));
    }
}
