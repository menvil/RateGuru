<?php

namespace Database\Factories;

use App\Enums\StudioSampleImportError;
use App\Enums\StudioSampleImportStatus;
use App\Models\StudioSampleImport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<StudioSampleImport>
 */
class StudioSampleImportFactory extends Factory
{
    protected $model = StudioSampleImport::class;

    /**
     * A queued import of a small JSON file of one piece, given by an
     * administrator, with no file stored: an import whose file must really be
     * read is asked for through RequestStudioSampleImportAction.
     */
    public function definition(): array
    {
        return [
            'created_by_user_id' => User::factory()->admin(),
            'source_name' => 'comments.json',
            'source_mime' => 'application/json',
            'file_path' => null,
            'status' => StudioSampleImportStatus::Queued,
            'attempt_id' => (string) Str::uuid(),
            'pieces_total' => 1,
            'pieces_done' => 0,
            'piece_bytes' => 120000,
            'current_part' => '0',
            'requested_at' => now(),
        ];
    }

    public function reading(int $piecesDone = 0): static
    {
        return $this->state(fn (): array => [
            'status' => StudioSampleImportStatus::Reading,
            'started_at' => now(),
            'pieces_done' => $piecesDone,
        ]);
    }

    /** Read, its samples waiting for the administrator. */
    public function review(int $found = 0): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => StudioSampleImportStatus::Review,
            'started_at' => now(),
            'finished_at' => now(),
            'pieces_done' => $attributes['pieces_total'] ?? 1,
            'current_part' => null,
            'found_count' => $found,
            'model' => 'gpt-4.1-mini-2025-04-14',
            'request_id' => 'resp_'.Str::random(12),
            'input_tokens' => 30000,
            'output_tokens' => 4000,
            'total_tokens' => 34000,
            'latency_ms' => 21000,
        ]);
    }

    public function saved(int $kept = 0): static
    {
        return $this->review()->state(fn (): array => [
            'status' => StudioSampleImportStatus::Saved,
            'kept_count' => $kept,
            'decided_at' => now(),
        ]);
    }

    public function discarded(): static
    {
        return $this->review()->state(fn (): array => [
            'status' => StudioSampleImportStatus::Discarded,
            'decided_at' => now(),
        ]);
    }

    public function failed(StudioSampleImportError $error = StudioSampleImportError::ProviderTimeout): static
    {
        return $this->state(fn (): array => [
            'status' => StudioSampleImportStatus::Failed,
            'error_code' => $error,
            'current_part' => null,
            'started_at' => now(),
            'finished_at' => now(),
        ]);
    }
}
