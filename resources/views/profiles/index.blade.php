@extends('profiles.layout')

@section('content')
    <h1>Profiles</h1>
    <form method="get">
        <input type="search" name="q" value="{{ $search }}" placeholder="Search username or name">
        <button>Search</button>
    </form>
    <table>
        <thead>
        <tr><th>Username</th><th>Account</th><th class="num">Likes</th><th class="num">Rev</th><th>Last success</th><th>Last failure</th><th>Next refresh</th><th>Pending</th></tr>
        </thead>
        <tbody>
        @forelse ($profiles as $profile)
            <tr>
                <td><a href="{{ route('profiles.show', $profile) }}">{{ $profile->username }}</a></td>
                <td>{{ $profile->account?->name }}</td>
                <td class="num">{{ $profile->likes === null ? '—' : number_format($profile->likes) }}</td>
                <td class="num">{{ $profile->revision ?? '—' }}</td>
                <td class="ok">{{ $profile->last_succeeded_at?->diffForHumans() ?? '—' }}</td>
                <td class="bad">{{ $profile->last_failure_reason ? $profile->last_failure_reason.' '.$profile->last_failed_at?->diffForHumans() : '' }}</td>
                <td>{{ $profile->next_refresh_at?->diffForHumans() ?? 'due' }}</td>
                <td>{{ $profile->pending_refresh_id ? 'queued '.$profile->refresh_queued_at?->diffForHumans() : '' }}</td>
            </tr>
        @empty
            <tr><td colspan="8" class="muted">No profiles. Add one with <code>php artisan profiles:fetch &lt;username&gt;</code>.</td></tr>
        @endforelse
        </tbody>
    </table>
    {{ $profiles->links() }}
@endsection
