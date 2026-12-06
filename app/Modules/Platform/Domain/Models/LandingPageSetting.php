<?php

namespace App\Modules\Platform\Domain\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LandingPageSetting extends Model
{
    protected $table = 'landing_page_settings';

    protected $fillable = [
        'locale',
        'page_title',
        'meta_description',
        'meta_keywords',
        'og_title',
        'og_description',
        'og_image',
        'published_version_id',
        'updated_by',
    ];

    protected $casts = [
        'published_version_id' => 'integer',
        'updated_by' => 'integer',
    ];

    public function publishedVersion(): BelongsTo
    {
        return $this->belongsTo(LandingPageVersion::class, 'published_version_id');
    }
}
