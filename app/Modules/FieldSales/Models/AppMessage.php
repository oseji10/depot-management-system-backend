<?php

namespace App\Modules\FieldSales\Models;

use App\Support\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

class AppMessage extends Model
{
    use BelongsToStore;

    protected $table = 'van_app_messages';

    protected $guarded = [];

    public function recipients(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(AppMessageRecipient::class, 'van_app_message_id');
    }

    public function sender(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'sent_by');
    }
}
