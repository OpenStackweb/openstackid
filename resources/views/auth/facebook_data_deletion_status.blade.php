@extends('layout')
@section('title')
    <title>Welcome to {{ Config::get("app.app_name") }} - Facebook Data Deletion Status</title>
@append
@section('scripts')
    <script type="application/javascript">
    </script>
@append

@section('content')
    <div class="container">
        <div class="well">
            <h3>Facebook Data Deletion Request Status</h3>
            <p>Confirmation code: <strong>{{ $result['confirmation_code'] }}</strong></p>
            @if($result['status'] === \App\Services\Auth\IFacebookDataDeletionService::StatusCompleted)
                <p>The link between your account and Facebook and the profile picture we received from Facebook have been removed.</p>
                <p>Your account itself was not deleted: its email address, name and the rest of its data are kept so that you can keep using it. To request the deletion of your account, email <a href="mailto:{{ Config::get('app.help_email') }}">{{ Config::get('app.help_email') }}</a>.</p>
            @else
                <p>No account linked to this Facebook identifier was found, so there was no Facebook data to remove.</p>
            @endif
        </div>
    </div>
@endsection
