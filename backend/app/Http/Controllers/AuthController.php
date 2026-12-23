<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    public function showLogin()
    {
        if (Auth::check()) {
            return redirect()->route('vr');
        }
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);
        // 登录限流：按 IP+邮箱 每分钟 5 次
        $key = 'login:' . sha1(strtolower($data['email']) . '|' . $request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);
            return back()->withErrors(['email' => "尝试次数过多，请 {$seconds} 秒后再试。"])->onlyInput('email');
        }
        RateLimiter::hit($key, 60);
        if (Auth::attempt($data, $request->boolean('remember'))) {
            RateLimiter::clear($key); // 登录成功即清除失败计数，避免误伤后续正常登录
            $request->session()->regenerate();
            return redirect()->intended(route('vr'));
        }
        return back()->withErrors(['email' => '账号或密码错误。'])->onlyInput('email');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('login');
    }
}
