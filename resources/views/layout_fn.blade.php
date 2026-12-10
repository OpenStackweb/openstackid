<!DOCTYPE html>
<html lang="en">
<head>
    @yield('title')
    <base href="{!! Config::get('app.url') !!}" target="_blank">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="shortcut icon" href="{!! Config::get('app.tenant_favicon') !!}"/>
    @yield('meta')
    {!! style_to('assets/css/index.css') !!}
    {!! style_to('assets/css/main.css') !!}
    {!! style_to('assets/bootstrap-tagsinput/bootstrap-tagsinput-typeahead.css') !!}
    {!! style_to('assets/bootstrap-tagsinput/bootstrap-tagsinput.css') !!}
    {!! style_to('assets/sweetalert2/sweetalert2.css') !!}
    @yield('css')
</head>
<body style="background: #FAFAF7;">

{{-- FN layout: full-page light panel with the logo centered above the page content (see emails.email_layout_fn for the email counterpart) --}}
<div style="min-height: 100vh; padding: 3rem 1rem; box-sizing: border-box;">
    <div style="max-width: 480px; margin: 0 auto; text-align: center;">
        <div style="margin: 0 0 2.5rem;">
            <a href="/" target="_self"><img alt="{!! Config::get("app.app_name") !!}"
                                            src="{!! Config::get('app.logo_url') !!}"
                                            style="height: 44px; width: auto; display: inline-block;"></a>
        </div>
        @yield('content')
    </div>
</div>
{!! script_to('assets/index.js') !!}
{!! script_to('assets/js/ajax.utils.js') !!}
{!! script_to('assets/js/jquery.cleanform.js') !!}
{!! script_to('assets/js/jquery.serialize.js') !!}
{!! script_to('assets/js/jquery.validate.additional.custom.methods.js') !!}
{!! script_to('assets/typeahead/typeahead.bundle.js') !!}
{!! script_to('assets/bootstrap-tagsinput/bootstrap-tagsinput.js') !!}
{!! script_to('assets/sweetalert2/sweetalert2.js') !!}
{!! script_to('assets/urijs/URI.min.js') !!}
{!! script_to('assets/js/jquery-ajax-loader.js') !!}
@yield('scripts')
<span class="version hidden">{!! Config::get('app.version') !!}</span>
</body>
</html>
