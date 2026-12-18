@extends('profiles.layout')

@section('title', $profile->username)

@section('content')
    <p><a href="{{ route('profiles.index') }}">&larr; Profiles</a></p>
    <h1>{{ $profile->name ?? $profile->username }} <span class="muted">{{ '@'.$profile->username }}</span></h1>
    <dl>
        <dt>Account</dt><dd>{{ $profile->account?->name }}</dd>
        <dt>Likes</dt><dd>{{ $profile->likes === null ? 'never fetched' : number_format($profile->likes) }}</dd>
        <dt>Revision</dt><dd>{{ $profile->revision ?? '—' }}</dd>
        <dt>Posts / photos / videos</dt><dd>{{ $profile->posts_count ?? '—' }} / {{ $profile->photos_count ?? '—' }} / {{ $profile->videos_count ?? '—' }}</dd>
        <dt>Last attempt</dt><dd>{{ $profile->last_attempted_at ?? '—' }}</dd>
        <dt>Last successful refresh</dt><dd class="ok">{{ $profile->last_succeeded_at ?? '—' }}</dd>
        <dt>Last failure</dt><dd class="bad">{{ $profile->last_failed_at ? $profile->last_failed_at.' — '.$profile->last_failure_reason.' (HTTP '.($profile->last_failure_status ?? 'n/a').'): '.$profile->last_failure_message : '—' }}</dd>
        <dt>Consecutive failures</dt><dd>{{ $profile->consecutive_failures }}</dd>
        <dt>Next refresh</dt><dd>{{ $profile->next_refresh_at ?? 'due' }}</dd>
    </dl>

    <h2>Recent attempts</h2>
    <table>
        <thead><tr><th>When</th><th>Refresh</th><th>#</th><th>Handler</th><th>Outcome</th><th>HTTP</th><th class="num">Rev</th><th class="num">Likes</th><th class="num">ms</th><th>Detail</th></tr></thead>
        <tbody>
        @foreach ($attempts as $attempt)
            <tr>
                <td>{{ $attempt->created_at }}</td>
                <td class="muted">{{ substr($attempt->refresh_id, 0, 8) }}</td>
                <td>{{ $attempt->attempt }}</td>
                <td>{{ $attempt->handler }}</td>
                <td class="{{ $attempt->outcome->isSuccessfulRefresh() ? 'ok' : 'bad' }}">{{ $attempt->outcome->value }}</td>
                <td>{{ $attempt->http_status }}</td>
                <td class="num">{{ $attempt->revision }}</td>
                <td class="num">{{ $attempt->likes === null ? '' : number_format($attempt->likes) }}</td>
                <td class="num">{{ $attempt->duration_ms }}</td>
                <td class="muted">{{ $attempt->message }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <h2>Stored profile data</h2>
    <pre>{{ json_encode($profile->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
@endsection
