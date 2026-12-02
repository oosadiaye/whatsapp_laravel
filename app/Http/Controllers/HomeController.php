<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Navigation\AppModules;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The home screen: one tile per module the signed-in person has at least one page in. */
class HomeController extends Controller
{
    public function __invoke(Request $request): View
    {
        $user = $request->user();

        return view('home', ['modules' => AppModules::visibleTo($user), 'user' => $user]);
    }
}
