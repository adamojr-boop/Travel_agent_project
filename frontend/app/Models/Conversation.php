<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Conversation extends Model
{
    protected $fillable = ['titolo', 'user_id'];

    protected $casts = [
        'confirmed_stops' => 'array',
        'stop_proposal' => 'array',
        'stop_revision' => 'integer',
    ];

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }
}