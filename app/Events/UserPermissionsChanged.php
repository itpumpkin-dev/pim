<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Pushed the moment a logged-in user's effective permissions change. The
 * server already applies the new permissions on their next request; this
 * tells the page they have open (built with the old ones: menus, buttons)
 * to suggest a refresh — PermissionsChangedToast. Nobody is signed out.
 */
class UserPermissionsChanged implements ShouldBroadcastNow
{
    use InteractsWithSockets;

    public function __construct(public int $userId) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('user.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'permissions.changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [];
    }
}
