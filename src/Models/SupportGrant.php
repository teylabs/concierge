<?php

namespace Tey\Concierge\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An owner's consent to support access (features.support_access), for one workspace and a set time. A support
 * session signs in as user_id, the owner who allowed it. Open until it expires or is revoked.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $user_id
 * @property CarbonInterface $expires_at
 * @property CarbonInterface|null $revoked_at
 * @property int|null $revoked_by_id
 */
class SupportGrant extends Model
{
    protected $table = 'support_grants';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }

    /** @return HasMany<SupportSession, $this> */
    public function sessions(): HasMany
    {
        return $this->hasMany(SupportSession::class, 'support_grant_id');
    }
}
