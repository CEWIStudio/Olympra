<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\Setting;
use App\Services\Branding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BrandingController extends Controller
{
    public function adminerCss(): \Illuminate\Http\Response
    {
        $branding = Branding::publicSettings();
        $stored = Branding::current();
        $origin = Branding::pgAdminOrigin();
        abort_if($origin === '', 404);
        $logo = $origin.($stored['logoFile'] ? '/branding/media/'.$stored['logoFile'] : '/favicon.svg');
        $background = $origin.($stored['backgroundFile'] ? '/branding/media/'.$stored['backgroundFile'] : '/images/observatory.png');
        $css = ':root { --olympra-logo: url("'.$logo.'"); --olympra-background: url("'.$background.'");'
            .' --olympra-accent: '.$branding['accentColor'].'; --olympra-primary: '.$branding['primaryColor'].';'
            .' --olympra-primary-text: '.$branding['primaryText'].'; }';

        return response($css, 200, [
            'Content-Type' => 'text/css; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
        ]);
    }

    public function pgAdminCss(): \Illuminate\Http\Response
    {
        $branding = Branding::current();
        $logo = $branding['logoFile'] ? 'media/'.$branding['logoFile'] : '../favicon.svg';
        $background = $branding['backgroundFile'] ? 'media/'.$branding['backgroundFile'] : '../images/observatory.png';
        $variables = 'body { --olympra-logo: url("'.$logo.'"); --olympra-background: url("'.$background.'");'
            .' --olympra-accent: '.$branding['accentColor'].'; }';

        return response($variables."\n".File::get(resource_path('css/pgadmin-login.css')), 200, [
            'Content-Type' => 'text/css; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
        ]);
    }

    public function show(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'admin', 403);

        return response()->json(Branding::publicSettings());
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $data = $request->validate([
            'primaryColor' => ['sometimes', 'required', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'accentColor' => ['sometimes', 'required', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'logo' => ['nullable', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'mimetypes:image/png,image/jpeg,image/webp', 'max:1024', 'dimensions:max_width=4096,max_height=4096'],
            'background' => ['nullable', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'mimetypes:image/png,image/jpeg,image/webp', 'max:4096', 'dimensions:max_width=6000,max_height=4000'],
            'removeLogo' => ['sometimes', 'boolean'], 'removeBackground' => ['sometimes', 'boolean'], 'reset' => ['sometimes', 'boolean'],
        ]);
        $newFiles = [];
        try {
            foreach (['logo', 'background'] as $key) {
                if ($request->hasFile($key) && ! $request->boolean('reset')) {
                    File::ensureDirectoryExists(Branding::directory(), 0750);
                    $upload = $request->file($key);
                    $extension = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$upload->getMimeType()];
                    $name = bin2hex(random_bytes(32)).'.'.$extension;
                    $upload->move(Branding::directory(), $name);
                    $newFiles[$key.'File'] = $name;
                }
            }
            DB::transaction(function () use ($request, $data, $newFiles): void {
                $current = Setting::query()->lockForUpdate()->find(1)?->value ?? Setting::current();
                $brand = Branding::current();
                if ($request->boolean('reset')) {
                    unset($current['branding']);
                } else {
                    foreach (['primaryColor', 'accentColor'] as $key) {
                        if (isset($data[$key])) {
                            $brand[$key] = $data[$key];
                        }
                    }
                    foreach (['logo', 'background'] as $key) {
                        if ($request->boolean('remove'.ucfirst($key))) {
                            $brand[$key.'File'] = null;
                        }
                    }
                    $current['branding'] = [...$brand, ...$newFiles];
                }
                Setting::saveCurrent($current);
                AuditEvent::record($request->user()->subject, 'branding.updated');
            });
        } catch (\Throwable $error) {
            foreach ($newFiles as $name) {
                File::delete(Branding::directory().DIRECTORY_SEPARATOR.$name);
            }
            throw $error;
        }

        return response()->json(Branding::publicSettings());
    }

    public function media(string $file): BinaryFileResponse
    {
        abort_unless(preg_match('/^[a-f0-9]{64}\.(png|jpg|webp)$/D', $file), 404);
        $path = Branding::directory().DIRECTORY_SEPARATOR.$file;
        abort_unless(is_file($path) && ! is_link($path), 404);
        $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][pathinfo($file, PATHINFO_EXTENSION)];

        return response()->file($path, ['Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox", 'Cache-Control' => 'public, max-age=31536000, immutable']);
    }
}
