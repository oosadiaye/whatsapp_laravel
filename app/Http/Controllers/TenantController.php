<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\View\View;

/** Thin transport for the Tenants module pages; both pages are Livewire components that re-check permissions on every action. */
class TenantController extends Controller
{
    public function index(): View
    {
        return view('tenants.index');
    }

    public function platforms(): View
    {
        return view('tenants.platforms');
    }
}
