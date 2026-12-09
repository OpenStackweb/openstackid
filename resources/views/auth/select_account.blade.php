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
            'removeAccountEndpoint' => URL::action('UserController@removeRememberedAccount'),
            'useAnotherUrl'         => URL::action('UserController@getLogin', ['use_another' => '1']),
            'loginUrl'              => URL::action('UserController@getLogin'),
        ];
    @endphp
    <script>
        const config = @json($config);
    </script>
    {!! script_to('assets/selectAccount.js') !!}
@append
