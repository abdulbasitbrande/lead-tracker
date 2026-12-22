<?php

namespace App\Http\Controllers;

use App\Support\Branding;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the pictures people uploaded: team members' photos and the agency's logo and icon (public disk, folders
 * "avatars" and "branding"). A route instead of the storage link, which some shared hosts refuse; the CRM did the
 * same. Public, because the sign-in pages show the logo; file names are random. Nothing else on the disk is served.
 */
class MediaController extends Controller
{
    public function __invoke(string $path): Response
    {
        abort_unless(preg_match('#^(' . Branding::AVATARS . '|' . Branding::FILES . ')/[A-Za-z0-9._-]+\.(png|jpe?g|webp|gif|ico)$#i', $path) === 1, 404);
        abort_unless(Storage::disk('public')->exists($path), 404);

        return Storage::disk('public')->response($path, null, [
            'Cache-Control' => 'public, max-age=604800',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
