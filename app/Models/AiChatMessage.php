<?php

namespace Pterodactyl\Models;

/**
 * A persisted message in a user's AI assistant conversation for one server.
 */
class AiChatMessage extends Model
{
    protected $table = 'ai_chat_messages';

    protected $fillable = [
        'server_id',
        'user_id',
        'role',
        'content',
        'actions',
        'model',
    ];

    protected $casts = [
        'server_id' => 'integer',
        'user_id' => 'integer',
        'actions' => 'array',
    ];
}
