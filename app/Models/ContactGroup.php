<?php

namespace App\Models;

use App\Models\Concerns\OwnedByUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ContactGroup extends Model
{
    use SoftDeletes, OwnedByUser;

    protected $fillable = [
        'user_id',
        'managed_platform_id',
        'managed_key',
        'name',
        'description',
        'contact_count',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class, 'contact_group', 'group_id', 'contact_id');
    }

    /**
     * The id of a group the signed-in user may see (the per-owner visibility scope applies), or null. Lets a page accept
     * `?group=ID` without trusting it: an id the person cannot see, or garbage, simply preselects nothing.
     */
    public static function visibleIdOrNull(mixed $value): ?int
    {
        if (! is_scalar($value) || ! ctype_digit((string) $value) || (string) $value === '') {
            return null;
        }

        $id = static::query()->whereKey((int) $value)->value('id');

        return $id === null ? null : (int) $id;
    }

    public function getContactCountAttribute($value): int
    {
        return $value ?? $this->contacts()->count();
    }
}
