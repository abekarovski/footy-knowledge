<?php

namespace App\Models;

use App\Enums\LexiconSource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A word Longest Word accepts and can pick as the computer's word. word is A-Z only, 2 to 12 letters.
 *
 * @property int $id
 * @property string $word
 * @property string $display
 * @property int $length
 * @property LexiconSource $source
 * @property int|null $entity_id
 * @property bool $enabled
 */
#[Fillable(['word', 'display', 'length', 'source', 'entity_id', 'enabled'])]
class LexiconWord extends Model
{
    /** Same as the column defaults, so a new model matches its row. */
    protected $attributes = ['enabled' => true];

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    protected function casts(): array
    {
        return [
            'source' => LexiconSource::class,
            'length' => 'integer',
            'enabled' => 'boolean',
        ];
    }
}
