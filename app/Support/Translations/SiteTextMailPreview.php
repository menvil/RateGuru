<?php

namespace App\Support\Translations;

use App\Enums\SocialProvider;
use App\Enums\UserRole;
use App\Mail\ContactMessageMail;
use App\Models\User;
use App\Notifications\ChallengePrizeGivenNotification;
use App\Notifications\EmailAddressChangedNotification;
use App\Notifications\SocialAccountConnectedNotification;
use App\Notifications\SocialAccountDisconnectedNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Traits\Localizable;
use LogicException;

/**
 * An email that carries a line of the site's own text, drawn in one language
 * the way its reader gets it, with that line marked — so a translator sees a
 * button or a subject where it stands, not as a line alone.
 *
 * Each line of lang/{locale}/mail.php belongs to one email (verifying an
 * address, resetting a password, setting a first one, a contact message, a
 * changed address, a linked or unlinked account); the lines every email
 * shares — the greeting, the sign-off, the footer — are shown in the password
 * reset one. The email is built by the very code that sends it, for a sample
 * reader who exists nowhere, and is never sent: a new member who has not
 * confirmed their address for the address email and the greeting such a reader
 * gets, one who has for the rest, so each line is drawn where it is read. A line no email shows — one
 * kept for an error notice, or one nothing reads any more — is drawn in none.
 *
 * The line is marked by giving the translator, for this one rendering, the
 * line it holds wrapped in two private-use characters, which survive escaping
 * and become <mark> once the email is drawn; the line is given back exactly
 * as it was held before anything else is read, the rendering failing or not.
 * No line of mail text counts a number, so a line is wrapped whole. A language that lacks the line is
 * drawn as its readers get it — in English — and nothing is marked.
 */
final class SiteTextMailPreview
{
    use Localizable;

    private const string START = "\u{E000}";

    private const string END = "\u{E001}";

    private const string MARK_STYLE = '<style>.rg-mail-preview-mark{background:#fef08a;color:#111827;outline:2px solid #f59e0b;outline-offset:1px;border-radius:2px}</style>';

    public function supports(string $key): bool
    {
        return str_starts_with($key, 'mail.');
    }

    /**
     * The email the line belongs to, in the language given: its subject and
     * its HTML, the line marked in either — the subject in three parts, the
     * marked one in the middle — and, when the line is marked nowhere, why:
     * the language lacks it (its readers get the English), or no email shown
     * here reads it.
     *
     * @return array{subject: array{0: string, 1: string, 2: string}, html: string, marked: bool, unmarked: ?string}|null
     */
    public function render(SiteText $text, string $locale): ?array
    {
        if (! $this->supports($text->key)) {
            return null;
        }

        $translator = app('translator');
        $translator->load('*', 'mail', $locale);
        // The line as the translator holds it, given back exactly; none when the language lacks it.
        $held = $translator->hasForLocale($text->key, $locale) ? $translator->get($text->key, [], $locale, false) : null;
        $marks = is_string($held);

        if ($marks) {
            $translator->addLines([$text->key => self::START.$held.self::END], $locale);
        }

        try {
            [$subject, $html] = $this->withLocale($locale, fn (): array => $this->build($text->key));
        } finally {
            if ($marks) {
                $translator->addLines([$text->key => $held], $locale);
            }
        }

        $marked = str_contains($subject.$html, self::START);
        $html = str_replace([self::START, self::END], ['<mark class="rg-mail-preview-mark">', '</mark>'], $html);
        $parts = preg_split('/['.self::START.self::END.']/u', $subject) ?: [$subject];

        return [
            'subject' => count($parts) === 3 ? [$parts[0], $parts[1], $parts[2]] : [str_replace([self::START, self::END], '', $subject), '', ''],
            'html' => self::framed($html),
            'marked' => $marked,
            'unmarked' => $marked ? null : ($marks ? 'unused' : 'missing'),
        ];
    }

    /**
     * The email as the frame shows it, keeping its own look: the mark's style
     * added, and every link opened away from the frame — which the frame's
     * sandbox then refuses, so nothing in the preview leads anywhere.
     */
    private static function framed(string $html): string
    {
        $head = self::MARK_STYLE.'<base target="_blank">';

        return match (true) {
            str_contains($html, '</head>') => str_replace('</head>', $head.'</head>', $html),
            (bool) preg_match('/<body[^>]*>/i', $html) => (string) preg_replace('/<body[^>]*>/i', '$0'.$head, $html, 1),
            default => $head.$html,
        };
    }

    /** @return array{0: string, 1: string} the subject and the HTML of the email the key belongs to */
    private function build(string $key): array
    {
        $unconfirmed = str_starts_with($key, 'mail.verify.') || $key === 'mail.fallback_greeting';
        $reader = self::reader($unconfirmed, withPassword: ! str_starts_with($key, 'mail.set_password.'));

        if (str_starts_with($key, 'mail.contact.')) {
            $mail = new ContactMessageMail('Alex Morgan', 'alex@example.com', 'A question about my account', "Hello,\nI would like to change my username.");

            return [(string) $mail->envelope()->subject, (string) $mail->render()];
        }

        $message = match (true) {
            $unconfirmed => (new VerifyEmail)->toMail($reader),
            str_starts_with($key, 'mail.email_changed.') => (new EmailAddressChangedNotification('alex.new@example.com'))->toMail($reader),
            str_starts_with($key, 'mail.social.disconnected.') => (new SocialAccountDisconnectedNotification(SocialProvider::Google, 'alex.morgan@example.com'))->toMail($reader),
            str_starts_with($key, 'mail.social.') => (new SocialAccountConnectedNotification(SocialProvider::Google, 'alex.morgan@example.com'))->toMail($reader),
            // A prize's email, of no challenge there is: its lines drawn without a challenge's name or a code.
            str_starts_with($key, 'mail.challenge_prize.') => (new ChallengePrizeGivenNotification(0, 0, withJourney: true))->toMail($reader),
            default => (new ResetPassword('preview'))->toMail($reader),
        };

        // Laravel's own emails are drawn by the site's MailMessage (MailLocalizationServiceProvider), never a Mailable.
        if (! $message instanceof MailMessage) {
            throw new LogicException('An email the preview draws is not a MailMessage.');
        }

        return [(string) $message->subject, (string) $message->render()];
    }

    /**
     * Who the sample email is to: a new member, with their address confirmed
     * or not — unconfirmed, the address email says when such an account goes —
     * and with a password or none yet, which is another password email.
     * A model never saved; nothing is written for it.
     */
    private static function reader(bool $unconfirmed, bool $withPassword): User
    {
        $reader = (new User)->forceFill([
            'id' => 0,
            'name' => 'Alex',
            'username' => 'alex',
            'email' => 'alex@example.com',
            'role' => UserRole::User,
            'email_verified_at' => $unconfirmed ? null : now(),
            'created_at' => now(),
        ]);

        // Set past the cast, which would hash it: the email asks only whether there is one.
        return $reader->setRawAttributes([...$reader->getAttributes(), 'password' => $withPassword ? 'preview' : null]);
    }
}
