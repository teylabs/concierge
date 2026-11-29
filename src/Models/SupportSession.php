<?php

namespace Tey\Concierge\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One support session: operator_id signed in as user_id under a grant, from started_at until ended_at.
 * end_reason is `ended` (the operator ended it), `expired`, `revoked` (the owner ended the access) or `signed_out`.
 *
 * @property int $id
 * @property int $support_grant_id
 * @property int $workspace_id
 * @property int|null $operator_id
 * @property int $user_id
 * @property CarbonInterface $started_at
 * @property CarbonInterface|null $ended_at
 * @property string|null $end_reason
 * @property-read SupportGrant $grant
 */
class SupportSession extends Model
{
    protected $table = 'support_sessions';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SupportGrant, $this> */
    public function grant(): BelongsTo
    {
        return $this->belongsTo(SupportGrant::class, 'support_grant_id');
    }

    public function isLive(): bool
    {
        return $this->ended_at === null && $this->grant->isOpen();
    }
}
