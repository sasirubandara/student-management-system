<?php

namespace Tests\Support;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AcademicAuditActorProbe
{
    private User $alternate;

    private int $lastAuditId;

    private ?array $guardTransition = null;

    public function __construct(private User $actor, private string $state)
    {
        $this->alternate = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $this->lastAuditId = (int) AuditLog::query()->max('id');
    }

    public function input(): array
    {
        return [
            'actor_id' => $this->alternate->id,
            'user_id' => $this->alternate->id,
            'created_by' => $this->alternate->id,
        ];
    }

    public function watch(string $model, string $hook): void
    {
        $model::$hook(function (): void {
            $this->changeGuard();
        });
    }

    public function watchSubjectLink(bool $assign): void
    {
        DB::listen(function (QueryExecuted $query) use ($assign): void {
            $operation = $assign ? 'insert into' : 'delete from';
            $sql = str_replace(['"', chr(96)], '', strtolower($query->sql));

            if (str_starts_with($sql, $operation.' academic_class_subject ')) {
                $this->changeGuard();
            }
        });
    }

    public function changeGuard(): void
    {
        if ($this->guardTransition !== null) {
            return;
        }

        $guard = Auth::guard('web');
        $before = $guard->id();

        if ($this->state === 'replaced') {
            $guard->setUser($this->alternate);
        } elseif ($this->state === 'cleared') {
            $guard->forgetUser();
        }

        $this->guardTransition = [$before, $guard->id()];
    }

    /**
     * @param  array<int, array{0: string, 1: Model|null}>  $expected
     */
    public function assertEntries(array $expected): void
    {
        $after = match ($this->state) {
            'unchanged' => $this->actor->id,
            'replaced' => $this->alternate->id,
            'cleared' => null,
        };

        expect($this->guardTransition)->toBe([$this->actor->id, $after]);

        $entries = AuditLog::query()->where('id', '>', $this->lastAuditId)->get();
        expect($entries)->toHaveCount(count($expected));

        foreach ($expected as [$event, $target]) {
            $entry = $entries->where('event', $event)
                ->where('auditable_type', $target?->getMorphClass())
                ->where('auditable_id', $target?->getKey())
                ->sole();

            expect($entry->user_id)->toBe($this->actor->id);
        }
    }
}
