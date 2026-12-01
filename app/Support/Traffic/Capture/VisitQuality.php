<?php

namespace App\Support\Traffic\Capture;

/**
 * Which of a visit's signs say it was no person on their own, which only
 * when they come together, and whether the visit looks like a person's:
 * its page on screen and used — touched, clicked, typed or scrolled — with
 * no sign that is enough by itself and at most one of those that are not.
 *
 * Enough by itself: a crawler, a headless browser, an address on a hosting,
 * cloud or VPN network (iCloud Private Relay is not flagged), a page not
 * opened as one (BotSignals), WebDriver, an automation tool or BotD calling
 * it a bot, and the page inside another site's frame (PresenceChecks). Only
 * together: a time zone, touch, screen, graphics or system not of what the
 * browser says it is, input while hidden, scripted input (PresenceChecks),
 * and Client Hints not of its User-Agent (BotSignals) — a VPN moves a
 * person's address, a privacy browser hides its time zone. A share of such
 * visits, never one alone, judges a place.
 */
final class VisitQuality
{
    /** The bot_flags enough by themselves. */
    public const int HARD_BOT_FLAGS = BotSignals::CRAWLER | BotSignals::HEADLESS | BotSignals::DATACENTER | BotSignals::NOT_A_PAGE;

    /** The quality_flags enough by themselves. */
    public const int HARD_QUALITY_FLAGS = PresenceChecks::WEBDRIVER | PresenceChecks::AUTOMATION | PresenceChecks::FRAMED;

    /** A browser something drives: WebDriver, an automation tool's marks or BotD's verdict, and a headless one. */
    public const int AUTOMATION_QUALITY_FLAGS = PresenceChecks::WEBDRIVER | PresenceChecks::AUTOMATION;

    public const int AUTOMATION_BOT_FLAGS = BotSignals::HEADLESS;

    /** @var list<int> the quality_flags that count only together, each one bit */
    public const array SOFT_QUALITY_FLAGS = [
        PresenceChecks::TIME_ZONE,
        PresenceChecks::TOUCH,
        PresenceChecks::SCREEN,
        PresenceChecks::GRAPHICS,
        PresenceChecks::PLATFORM,
        PresenceChecks::HIDDEN_INPUT,
        PresenceChecks::SCRIPTED_INPUT,
    ];

    /** @var list<int> the bot_flags that count only together, each one bit */
    public const array SOFT_BOT_FLAGS = [BotSignals::HINTS_MISMATCH];

    /** How many of the signs that count only together a person's visit may have. */
    public const int MOST_SOFT = 1;

    public static function isHumanLike(int $botFlags, int $qualityFlags, bool $seen, bool $engaged): bool
    {
        return $seen && $engaged
            && ($botFlags & self::HARD_BOT_FLAGS) === 0
            && ($qualityFlags & self::HARD_QUALITY_FLAGS) === 0
            && self::softCount($botFlags, $qualityFlags) <= self::MOST_SOFT;
    }

    /** How many of the signs that count only together a visit has. */
    public static function softCount(int $botFlags, int $qualityFlags): int
    {
        $count = 0;

        foreach (self::SOFT_QUALITY_FLAGS as $flag) {
            $count += ($qualityFlags & $flag) !== 0 ? 1 : 0;
        }

        foreach (self::SOFT_BOT_FLAGS as $flag) {
            $count += ($botFlags & $flag) !== 0 ? 1 : 0;
        }

        return $count;
    }

    public static function softQualityMask(): int
    {
        return array_sum(self::SOFT_QUALITY_FLAGS);
    }

    public static function softBotMask(): int
    {
        return array_sum(self::SOFT_BOT_FLAGS);
    }
}
