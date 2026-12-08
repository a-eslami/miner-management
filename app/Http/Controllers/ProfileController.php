<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * GET /profile (profile.show): the signed-in user's profile page (7.1; design "API contracts").
 * It shows the current picture (or the user's initials when there is none), the upload form and a
 * link to the two-factor authentication settings.
 */
final class ProfileController extends Controller
{
    public function show(Request $request): View
    {
        return view('profile.show', ['user' => $request->user()]);
    }
}
