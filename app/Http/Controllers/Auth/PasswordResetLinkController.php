<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\FormSendGuard;
use App\Support\TurnstileVerifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    public const FORM = 'password-reset';

    /** Same answer for every outcome, so the form never reveals which addresses exist. */
    public const NEUTRAL_STATUS = 'If that address has an account, we have emailed a password reset link. Please check your inbox.';

    /**
     * Display the password reset link request view.
     */
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * Handle an incoming password reset link request.
     *
     * @throws ValidationException
     */
    public function store(Request $request, TurnstileVerifier $turnstile, FormSendGuard $guard): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $email = (string) $request->input('email');

        if ($turnstile->passes($request) && $guard->reserve(self::FORM, $email)) {
            $status = Password::sendResetLink(['email' => $email]);

            if ($status === Password::RESET_LINK_SENT) {
                $guard->recordSend(self::FORM);
            } else {
                $guard->release(self::FORM, $email);
            }
        }

        return back()->with('status', __(self::NEUTRAL_STATUS));
    }
}
