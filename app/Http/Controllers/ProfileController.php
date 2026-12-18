<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q', ''));

        $profiles = $search === ''
            ? Profile::query()->with('account')->orderBy('username')->paginate(50)
            : Profile::search($search)->query(fn ($query) => $query->with('account'))->paginate(50);

        return view('profiles.index', ['profiles' => $profiles->withQueryString(), 'search' => $search]);
    }

    public function show(Profile $profile): View
    {
        return view('profiles.show', [
            'profile' => $profile->load('account'),
            'attempts' => $profile->attempts()->latest('id')->limit(50)->get(),
        ]);
    }
}
