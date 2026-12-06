<?php

namespace App\Modules\Platform\Domain\Models;

use Illuminate\Database\Eloquent\Model;

class LandingPageMedia extends Model
{
    protected $table = 'landing_page_media';

    protected $fillable = [
        'disk',
        'path',
        'url',
        'original_name',
        'mime_type',
        'size_bytes',
        'uploaded_by',
    ];

    protected $casts = [
        'size_bytes' => 'integer',
        'uploaded_by' => 'integer',
    ];
}
