<?php

namespace App\Http\Controllers;

use App\Support\OrganizationLogo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class OrganizationController extends Controller
{
    /** Uploads or replaces an organization's logo (PNG, JPEG or WebP up to 1 MB). */
    public function storeLogo(Request $request, string $id)
    {
        $data = $request->validate(['logo' => 'required|file|mimes:png,jpg,jpeg,webp|mimetypes:image/png,image/jpeg,image/webp|max:1024'], [
            'logo.mimes' => 'الشعار يجب أن يكون صورة PNG أو JPG أو WebP.',
            'logo.mimetypes' => 'الشعار يجب أن يكون صورة PNG أو JPG أو WebP.',
            'logo.max' => 'حجم الشعار يجب ألا يتجاوز 1 ميغابايت.',
        ]);
        abort_unless(DB::table('organizations')->where('id', $id)->exists(), 404);
        $extension = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$data['logo']->getMimeType()] ?? 'png';
        $key = $data['logo']->storeAs('organization-logos', Str::uuid().'.'.$extension, 'local');
        abort_if($key === false, 500);

        $previous = DB::transaction(function () use ($id, $key) {
            $organization = DB::table('organizations')->where('id', $id)->lockForUpdate()->first();
            DB::table('organizations')->where('id', $id)->update(['logo_storage_key' => $key]);

            return $organization->logo_storage_key;
        });
        if ($previous !== null) {
            Storage::disk('local')->delete($previous);
        }

        return response()->json(['id' => (int) $id, 'logo_url' => OrganizationLogo::url($id, null, $key)], 201);
    }

    /** Removes the organization's logo, uploaded or bundled. */
    public function destroyLogo(string $id)
    {
        $previous = DB::transaction(function () use ($id) {
            $organization = DB::table('organizations')->where('id', $id)->lockForUpdate()->first();
            abort_if($organization === null, 404);
            DB::table('organizations')->where('id', $id)->update(['logo_storage_key' => null, 'logo_path' => null]);

            return $organization->logo_storage_key;
        });
        if ($previous !== null) {
            Storage::disk('local')->delete($previous);
        }

        return response()->noContent();
    }

    public function showLogo(string $id)
    {
        $key = DB::table('organizations')->where('id', $id)->value('logo_storage_key');
        abort_if($key === null || ! Storage::disk('local')->exists($key), 404);

        return Storage::disk('local')->response($key, null, [
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function index()
    {
        $tags = DB::table('organization_tag_assignments as assignments')
            ->join('organization_tags as tags', 'tags.id', '=', 'assignments.tag_id')
            ->orderBy('tags.name')->get(['assignments.organization_id', 'tags.id', 'tags.name'])
            ->groupBy('organization_id');

        return DB::table('organizations')->orderBy('name')->get(['id', 'name', 'logo_path', 'logo_storage_key', 'is_arab_federation'])
            ->map(fn ($organization) => [
                'id' => $organization->id,
                'name' => $organization->name,
                'is_arab_federation' => (bool) $organization->is_arab_federation,
                'logo_url' => OrganizationLogo::url($organization->id, $organization->logo_path, $organization->logo_storage_key),
                'tags' => $tags->get($organization->id, collect())->map(fn ($tag) => [
                    'id' => $tag->id,
                    'name' => $tag->name,
                ])->values(),
            ]);
    }

    public function store(Request $request)
    {
        return $this->save($request, null);
    }

    public function update(Request $request, string $id)
    {
        return $this->save($request, $id);
    }

    private function save(Request $request, ?string $id)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'is_arab_federation' => 'sometimes|boolean',
            'tag_ids' => 'present|array|max:100',
            'tag_ids.*' => 'required|integer|distinct|exists:organization_tags,id',
        ]);
        $organizationId = DB::transaction(function () use ($data, $id) {
            $fields = ['name' => $data['name']] + array_intersect_key($data, ['is_arab_federation' => true]);
            if ($id === null) {
                $id = DB::table('organizations')->insertGetId($fields);
            } else {
                $organization = DB::table('organizations')->where('id', $id)->lockForUpdate();
                abort_if($organization->first() === null, 404);
                $organization->update($fields);
                DB::table('organization_tag_assignments')->where('organization_id', $id)->delete();
            }
            if ($data['tag_ids'] !== []) {
                DB::table('organization_tag_assignments')->insert(array_map(
                    fn ($tag) => ['organization_id' => $id, 'tag_id' => $tag],
                    $data['tag_ids'],
                ));
            }

            return $id;
        });

        return response()->json(['id' => $organizationId], $id === null ? 201 : 200);
    }
}
