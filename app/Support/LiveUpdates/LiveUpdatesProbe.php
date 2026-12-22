<?php

namespace App\Support\LiveUpdates;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use Pusher\ApiErrorException;
use Throwable;

/**
 * Asks the live-updates service how it is: how many of this site's pages are connected, or why it does not say. Never
 * throws, and takes no longer than telling a page something does (config/live_updates.php). It keeps nothing and judges
 * nothing: what is too many or too long is the reader's to say.
 */
final readonly class LiveUpdatesProbe
{
    public function __construct(private LiveUpdates $live) {}

    public function read(): LiveUpdatesReading
    {
        if (! $this->live->isOn()) {
            return new LiveUpdatesReading(on: false);
        }

        $asked = hrtime(true);
        $connections = $trouble = null;

        try {
            $answer = $this->live->broadcaster()->getPusher()->get('/connections', associative: true);
            $connections = is_array($answer) && is_int($answer['connections'] ?? null) ? $answer['connections'] : null;
            $trouble = $connections === null ? LiveUpdatesTrouble::Unexpected : null;
        } catch (ConnectTimeoutException|NetworkTimeoutException|ResponseTimeoutException) {
            $trouble = LiveUpdatesTrouble::Timeout;
        } catch (ConnectException) {
            $trouble = LiveUpdatesTrouble::Refused;
        } catch (ApiErrorException $exception) {
            $trouble = in_array($exception->getCode(), [401, 404], true) ? LiveUpdatesTrouble::Keys : LiveUpdatesTrouble::Unexpected;
        } catch (Throwable) {
            $trouble = LiveUpdatesTrouble::Unexpected;
        }

        return new LiveUpdatesReading(true, $connections, intdiv(hrtime(true) - $asked, 1_000_000), $trouble);
    }
}
