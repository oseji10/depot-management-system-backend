<?php

namespace App\Modules\FieldSales\Models;

use Illuminate\Database\Eloquent\Model;

/** One van salesman a notification went to, and whether they have read it. Scoped through its notification. */
class AppMessageRecipient extends Model
{
    public $timestamps = false;

    protected $table = 'van_app_message_recipients';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['pushed_at' => 'datetime', 'read_at' => 'datetime'];
    }

    public function notification(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(AppMessage::class, 'van_app_message_id');
    }

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class);
    }
}
