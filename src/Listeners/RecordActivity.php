<?php

namespace Tey\Concierge\Listeners;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Activitylog\Contracts\Activity;
use Spatie\Activitylog\Exceptions\CouldNotLogActivity;
use Spatie\Activitylog\Models\Activity as ActivityModel;
use Tey\Concierge\Tenancy\Rls;

/**
 * The audit trail, through spatie/laravel-activitylog when it is installed (concierge.audit.enabled turns it off): every Concierge event (invitations,
 * roles, memberships, ownership, support access and sessions, app-wide users) and Laravel's Login and Logout become an activity in the `concierge` log.
 * The description and event are the event's name in snake case (`membership_removed`), the properties its public fields, and the causer its actor (the
 * operator, else the user). A workspace's event is written inside that workspace (Rls::within) and carries its `workspace_id` when the activity table
 * has one (Rls::stamp()), so a stamped table keeps it in that workspace. A sign-in or sign-out has the user as its subject and belongs to no
 * workspace, so it is written only to an unstamped table: a stamped one shows a user's rows to every workspace (signed_in_devices keeps them).
 * A causer who no longer exists (a member who deleted their account) is left off; its id stays in the properties.
 */
final class RecordActivity
{
    public const LOG = 'concierge';

    /** @var 'missing'|'plain'|'stamped'|null the activity table, as found after this boot */
    private static ?string $table = null;

    public static function register(): void
    {
        self::$table = null;
        if (! config('concierge.audit.enabled', true) || ! function_exists('activity')) {
            return;
        }
        Event::listen('Tey\\Concierge\\Events\\*', function (string $name, array $payload): void {
            (new self)->concierge($payload[0]);
        });
        Event::listen([Login::class, Logout::class], function (Login|Logout $event): void {
            (new self)->session($event);
        });
    }

    public function concierge(object $event): void
    {
        $properties = get_object_vars($event);
        $causer = $properties['actorId'] ?? $properties['operatorId'] ?? $properties['userId'] ?? null;
        $workspaceId = $properties['workspaceId'] ?? null;

        $this->record(Str::snake(class_basename($event)), is_int($causer) ? $causer : null, null, $properties, is_int($workspaceId) ? $workspaceId : null);
    }

    public function session(Login|Logout $event): void
    {
        if ($event->user instanceof Model && self::table() === 'plain') {
            $this->record($event instanceof Login ? 'signed_in' : 'signed_out', $event->user, $event->user, ['guard' => $event->guard], null);
        }
    }

    /** @param  array<string, mixed>  $properties */
    private function record(string $description, Model|int|null $causer, ?Model $subject, array $properties, ?int $workspaceId): void
    {
        if (self::table() === 'missing') {
            return;
        }
        $log = function () use ($description, $causer, $subject, $properties, $workspaceId): void {
            $logger = activity(self::LOG)->withProperties($properties)->event($description);
            try {
                $logger->causedBy($causer);
            } catch (CouldNotLogActivity) {
                $logger->causedByAnonymous();
            }
            if ($subject !== null) {
                $logger->performedOn($subject);
            }
            if ($workspaceId !== null && self::table() === 'stamped') {
                $logger->tap(function (Activity $activity) use ($workspaceId): void {
                    if ($activity instanceof Model) {
                        $activity->setAttribute('workspace_id', $workspaceId);
                    }
                });
            }
            $logger->log($description);
        };

        $workspaceId === null ? $log() : Rls::within($workspaceId, $log);
    }

    /**
     * Whether the activity table exists (until its migration runs there is nothing to write) and has a workspace_id column, asked once after each boot.
     *
     * @return 'missing'|'plain'|'stamped'
     */
    private static function table(): string
    {
        if (self::$table === null) {
            $model = config('activitylog.activity_model') ?? ActivityModel::class;
            $activity = is_string($model) && is_a($model, Model::class, true) ? new $model : null;
            $schema = Schema::connection($activity?->getConnectionName());
            self::$table = match (true) {
                $activity === null || ! $schema->hasTable($activity->getTable()) => 'missing',
                $schema->hasColumn($activity->getTable(), 'workspace_id') => 'stamped',
                default => 'plain',
            };
        }

        return self::$table;
    }
}
