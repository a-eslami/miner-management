<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Profile pictures are private to their owner (7.9; design "Policies", ADR-13, threat TH09).
 *
 * Applied as can:viewProfilePicture,user on profile-pictures.show, after route-model binding.
 * Another user's picture is denied as 404, and the uniform 404 renderer (bootstrap/app.php) makes
 * that response identical to the one for a user without a picture or a user that does not exist,
 * so the route does not reveal which users exist or have a picture.
 *
 * Found by Laravel's policy name guessing (App\Models\User -> App\Policies\UserPolicy).
 */
final class UserPolicy
{
    public function viewProfilePicture(User $actor, User $owner): Response
    {
        return $actor->is($owner) ? Response::allow() : Response::denyAsNotFound();
    }
}
