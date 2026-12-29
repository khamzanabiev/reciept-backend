<?php

use App\Events\StatisticsUpdated;
use App\Models\User;
use App\Services\AccessService;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function (User $user, string $id): bool {
    return (string) $user->id === $id;
});

Broadcast::channel(StatisticsUpdated::CHANNEL, function (User $user): bool {
    return app(AccessService::class)->hasRight($user, 'reports');
});
