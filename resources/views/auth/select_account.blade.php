@extends('reactapp_layout')
@section('title')
    <title>Choose an account - {{ Config::get("app.app_name") }}</title>
@append
@section('meta')
    <meta name="csrf-token" content="{{ csrf_token() }}">
@append
@section('css')
    {!! style_to('assets/css/selectAccount.css') !!}
@append
@section('scripts')
    @php
        $config = [
            'token'                 => csrf_token(),
            'appName'               => Config::get('app.app_name'),
            'appLogo'               => Config::get('app.logo_url'),
            'accounts'              => $accounts,
            'removeAccountEndpoint' => URL::action('UserController@removeRememberedAccount', $tenant_query),
            'useAnotherUrl'         => URL::action('UserController@getLogin', array_merge(['use_another' => '1'], $tenant_query)),
            'loginUrl'              => URL::action('UserController@getLogin', $tenant_query),
        ];
    @endphp
    <script>
        const config = @json($config);
    </script>
    {!! script_to('assets/selectAccount.js') !!}
@append
