<?php

namespace App\Modules\FieldSales\Models;

use App\Support\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

class AppRelease extends Model
{
    use BelongsToStore;

    protected $table = 'van_app_releases';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_current' => 'boolean', 'downloads' => 'integer', 'file_size' => 'integer'];
    }
}
