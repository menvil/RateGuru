<?php

namespace App\Actions\Studio\Concerns;

use App\Exceptions\Studio\CannotManageStudioSamplesException;
use App\Models\Concerns\LocksUsersInOrder;
use App\Models\User;
use App\Support\StudioAi\StudioSampleReadCall;

/**
 * What the sample library's writes share. An administrator's write takes its
 * locks in the project's order (docs/architecture/user-lifecycle.md): the
 * administrator's `users` row first — who may still manage Content Studio,
 * asked on the locked row — then the import or the sample. A worker's write
 * locks the import alone.
 */
trait ManagesStudioSampleLibrary
{
    use LocksUsersInOrder;

    /** @throws CannotManageStudioSamplesException when the administrator may no longer manage Content Studio */
    private function lockAdministrator(User $admin): User
    {
        $locked = $this->lockUsersInOrder((int) $admin->getKey())->get($admin->getKey());

        if ($locked === null || ! $locked->can('manage-studio-plans')) {
            throw CannotManageStudioSamplesException::becauseUserIsNotAllowed();
        }

        return $locked;
    }

    /**
     * An import's call metadata with one more call: the model and request id
     * of this one, its tokens and latency added to the others' — a sum stays
     * null only while no call reported one.
     *
     * @param  array{input_tokens: int|null, output_tokens: int|null, total_tokens: int|null, latency_ms: int|null}  $sofar
     * @return array{model: string, request_id: string|null, input_tokens: int|null, output_tokens: int|null, total_tokens: int|null, latency_ms: int}
     */
    private static function withCall(array $sofar, StudioSampleReadCall $call): array
    {
        $sum = fn (?int $before, ?int $now): ?int => $before === null && $now === null ? null : (int) $before + (int) $now;

        return [
            'model' => mb_substr($call->model, 0, 128),
            'request_id' => $call->requestId !== null ? mb_substr($call->requestId, 0, 255) : null,
            'input_tokens' => $sum($sofar['input_tokens'], $call->inputTokens),
            'output_tokens' => $sum($sofar['output_tokens'], $call->outputTokens),
            'total_tokens' => $sum($sofar['total_tokens'], $call->totalTokens),
            'latency_ms' => min(4_294_967_295, (int) $sofar['latency_ms'] + $call->latencyMs),
        ];
    }
}
