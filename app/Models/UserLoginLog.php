<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One sign-in to the team's pages, successful or failed (written by App\Services\SignInLog, shown on
 * Lead Dashboards → Sign-ins). Clients' sign-ins to their own dashboards are not kept here.
 */
class UserLoginLog extends Model
{
    public const SUCCESS = 'success';

    public const FAILED = 'failed';

    protected $fillable = [
        'user_id',
        'organization_id',
        'email',
        'ip_address',
        'user_agent',
        'status',
        'login_at',
    ];

    protected function casts(): array
    {
        return ['login_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** "Chrome" / "Windows" from the browser's user agent, for the Sign-ins page */
    public function device(): array
    {
        $agent = (string) $this->user_agent;
        if ($agent === '') {
            return ['browser' => 'Unknown', 'os' => 'Unknown'];
        }

        $os = match (true) {
            (bool) preg_match('/iphone|ipad/i', $agent) => 'iOS',
            (bool) preg_match('/android/i', $agent) => 'Android',
            (bool) preg_match('/windows|win32/i', $agent) => 'Windows',
            (bool) preg_match('/macintosh|mac os x/i', $agent) => 'macOS',
            (bool) preg_match('/linux/i', $agent) => 'Linux',
            default => 'Unknown OS',
        };
        $browser = match (true) {
            (bool) preg_match('/edge|edg/i', $agent) => 'Edge',
            (bool) preg_match('/opera|opr/i', $agent) => 'Opera',
            (bool) preg_match('/firefox/i', $agent) => 'Firefox',
            (bool) preg_match('/chrome/i', $agent) => 'Chrome',
            (bool) preg_match('/safari/i', $agent) => 'Safari',
            default => 'Unknown Browser',
        };

        return ['browser' => $browser, 'os' => $os];
    }
}
