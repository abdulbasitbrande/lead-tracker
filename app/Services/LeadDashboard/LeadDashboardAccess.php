<?php

namespace App\Services\LeadDashboard;

use App\Models\LeadDashboard;
use App\Models\User;

/**
 * Who runs the Client Lead Dashboards pages (/lead-dashboards: create client dashboards, edit them, work their
 * leads, export), managed on Lead Dashboards → Users (docs/lead-dashboards.md, "Users"):
 *
 * - Lead Dashboard Admins (the "Lead Dashboard Manager" role, and the super admin roles User::SUPER_ADMIN_ROLES): every
 *   client dashboard of their organization; they create and delete dashboards and manage these users.
 * - Lead Dashboard Members (an RM, "Lead Dashboard Member" role): only the client dashboards they are given. They work
 *   them (open, logins, landing pages, settings, import, export) but cannot create or delete dashboards or manage users.
 *
 * Anyone without one of these roles cannot sign in (LeadDashboard\AdminLoginController).
 */
class LeadDashboardAccess
{
    /** Shown as "Admin" on the Users page */
    public const ROLE = 'Lead Dashboard Manager';

    /** Shown as "Member" on the Users page */
    public const MEMBER_ROLE = 'Lead Dashboard Member';

    public const ROLES = [self::ROLE, self::MEMBER_ROLE];

    /** Can use the Lead Dashboards pages at all (and sign in at /lead-dashboards/login) */
    public static function canManage(mixed $user): bool
    {
        return $user instanceof User && ($user->isAdmin() || $user->hasAnyRole(self::ROLES));
    }

    /** Sees every dashboard of the organization, creates and deletes them, and manages the users */
    public static function seesAll(mixed $user): bool
    {
        return $user instanceof User && ($user->isAdmin() || $user->hasRole(self::ROLE));
    }

    /** May open and work this dashboard */
    public static function canAccess(mixed $user, LeadDashboard $dashboard): bool
    {
        if (! self::canManage($user) || (int) $dashboard->org_id !== (int) $user->org_id) {
            return false;
        }

        return self::seesAll($user) || $dashboard->members()->whereKey($user->id)->exists();
    }

    /** Has only these roles: only the Lead Dashboards pages */
    public static function only(mixed $user): bool
    {
        if (! $user instanceof User || $user->isAdmin()) {
            return false;
        }
        $roles = $user->getRoleNames();

        return $roles->isNotEmpty() && $roles->diff(self::ROLES)->isEmpty();
    }
}
