@extends('reactapp_layout')
@section('title')
    <title>Welcome to {{ Config::get("app.app_name") }} - Sign in </title>
@append
@section('meta')
    <meta http-equiv="X-XRDS-Location" content="{!! URL::action("OpenId\DiscoveryController@idp") !!}"/>
    <meta name="csrf-token" content="{{ csrf_token() }}">
@append
@section('css')
    {!! style_to('assets/css/login.css') !!}
@append
@section('content')

@append
@section('scripts')
    <script>

        let authError = '';
        @if(Session::has('flash_notice'))
            authError = '{!! Session::get("flash_notice") !!}';
        @else
            @foreach($errors->all() as $message)
            authError = '{!! $message !!}';
            @endforeach
        @endif

        let config = {
            token :  document.head.querySelector('meta[name="csrf-token"]').content,
            userName:'{{ Session::has('username') ? Session::get('username') : ""}}',
            realm: '{{isset($identity_select) ? $realm : ""}}',
            appName: '{{ Config::get("app.app_name") }}',
            appLogo: '{{  Config::get("app.logo_url") }}',
            formAction: '{{ URL::action("UserController@postLogin") }}',
            accountVerifyAction : '{{URL::action("UserController@getAccount")}}',
            emitOtpAction : '{{URL::action("UserController@emitOTP")}}',
            resendVerificationEmailAction: '{{ URL::action("UserController@resendVerificationEmail") }}',
            verify2faAction: '{{ URL::action("UserController@verify2FA") }}',
            resend2faAction: '{{ URL::action("UserController@resend2FA") }}',
            cancelLogin: '{{ URL::action("UserController@resetLogin") }}',
            recovery2faAction: '{{ URL::action("UserController@verify2FARecovery") }}',
            enrollRecoveryCodesAction: '{{ URL::action("Api\\UserApiController@enrollRecoveryCodes") }}',
            acknowledgeRecoveryCodesAction: '{{ URL::action("Api\\UserApiController@acknowledgeRecoveryCodes") }}',
            mfaMethod: '{{ Session::has("mfa_method") ? Session::get("mfa_method") : "email_otp" }}',
            authError: authError,
            captchaPublicKey: '{{ Config::get("services.turnstile.key") }}',
            flow: 'password',
            thirdPartyProviders: [
                @foreach($supported_providers as $provider => $label)
                {
                    label: "{{$label}}", name: "{{$provider}}"
                },
                @endforeach
            ],
            forgotPasswordAction: '{{ URL::action("Auth\ForgotPasswordController@showLinkRequestForm") }}',
            verifyEmailAction: '{{ URL::action("Auth\EmailVerificationController@showVerificationForm") }}',
            helpAction: 'mailto:{!! Config::get("app.help_email") !!}',
            createAccountAction: '{{ URL::action("Auth\RegisterController@showRegistrationForm") }}',
            allowNativeAuth: parseInt('{{ Config::get("auth.allows_native_auth", 1) }}') === 1 ? true : false,
            showInfoBanner: parseInt('{{ Config::get("app.show_info_banner", 0) }}') === 1 ? true : false,
            infoBannerContent: '{!! html_entity_decode(Config::get("app.info_banner_content")) !!}',
            otpLength: {{ Config::get("otp.length") }}
        }

        @if(Session::has('max_login_attempts_2_show_captcha'))
            config.maxLoginAttempts2ShowCaptcha = {{Session::get("max_login_attempts_2_show_captcha")}};
        @endif

        @if(Session::has('max_login_failed_attempts'))
            config.maxLoginFailedAttempts = {{Session::get("max_login_failed_attempts")}};
        @endif

        @if(Session::has('login_attempts'))
            config.loginAttempts = {{Session::get("login_attempts")}};
        @endif

        @if(Session::has(\App\Services\Auth\ILoginCaptchaGateService::CaptchaAttemptsSessionKey))
            config.captchaAttempts = {{ (int)Session::get(\App\Services\Auth\ILoginCaptchaGateService::CaptchaAttemptsSessionKey) }};
        @endif

        @if(Session::has('user_is_active'))
            config.user_is_active = {{Session::get("user_is_active")}};
        @endif

        @if(Session::has('user_fullname'))
            config.user_fullname = '{{Session::get("user_fullname")}}';
        @endif

        @if(Session::has('user_pic'))
            config.user_pic = '{{Session::get("user_pic")}}';
        @endif
        @if(Session::has('user_verified'))
            config.user_verified = {{Session::get('user_verified')}};
        @endif
        @if(Session::has('flow'))
            config.flow = '{{Session::get('flow')}}';
        @endif

        @if(Session::has('otp_length'))
            config.otpLength = {{Session::get("otp_length")}};
        @endif
        @if(Session::has('otp_lifetime'))
            {{-- Seed the countdown with the REMAINING lifetime: on a mid-challenge
                 refresh the full TTL would overstate how long the code is valid and
                 let the user burn rate-limited attempts on a server-expired code. --}}
            config.otpLifetime = {{ max(0, intval(Session::get("otp_lifetime")) - (Session::has("otp_issued_at") ? time() - intval(Session::get("otp_issued_at")) : 0)) }};
        @endif

        window.VERIFY_ACCOUNT_ENDPOINT = config.accountVerifyAction;
        window.EMIT_OTP_ENDPOINT = config.emitOtpAction;
        window.RESEND_VERIFICATION_EMAIL_ENDPOINT = config.resendVerificationEmailAction;
        window.VERIFY_2FA_ENDPOINT = config.verify2faAction;
        window.RESEND_2FA_ENDPOINT = config.resend2faAction;
        window.CANCEL_LOGIN_ENDPOINT = config.cancelLogin;
        window.RECOVERY_2FA_ENDPOINT = config.recovery2faAction;
        window.ENROLL_RECOVERY_CODES_ENDPOINT = config.enrollRecoveryCodesAction;
        window.ACKNOWLEDGE_RECOVERY_CODES_ENDPOINT = config.acknowledgeRecoveryCodesAction;
    </script>
    {!! script_to('assets/login.js') !!}
@append