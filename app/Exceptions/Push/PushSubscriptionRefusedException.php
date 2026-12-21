<?php

namespace App\Exceptions\Push;

use DomainException;

/**
 * Why a subscription was not kept: notifications are off, the mode doesn't
 * reach this person yet, or the address is already someone else's — known
 * by another auth secret — and knowing an address is not enough to take it.
 */
final class PushSubscriptionRefusedException extends DomainException {}
