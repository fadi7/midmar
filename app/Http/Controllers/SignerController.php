<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSignerRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** People who can sign issued letters and circulars. */
class SignerController extends Controller
{
    /** Active signers, for the draft forms. */
    public function index()
    {
        return DB::table('signers')->where('active', true)
            ->orderBy('name')->get(['id', 'name', 'title']);
    }

    /** All signers, active or not, for the management screen. */
    public function all()
    {
        return DB::table('signers')->orderByDesc('active')->orderBy('name')
            ->get(['id', 'name', 'title', 'active', 'has_signature', 'signature_storage_key'])
            ->map(fn ($signer) => $this->present($signer));
    }

    public function store(StoreSignerRequest $request)
    {
        $id = DB::table('signers')->insertGetId($request->validated());

        return response()->json(['id' => $id], 201);
    }

    public function update(Request $request, string $id)
    {
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:180',
            'title' => 'sometimes|required|string|max:180',
            'active' => 'sometimes|required|boolean',
        ]);
        abort_unless(DB::table('signers')->where('id', $id)->exists(), 404);
        if ($data !== []) {
            DB::table('signers')->where('id', $id)->update($data);
        }

        return $this->present(DB::table('signers')->where('id', $id)
            ->first(['id', 'name', 'title', 'active', 'has_signature', 'signature_storage_key']));
    }

    /** Uploads or replaces the signature image (PNG or JPEG up to 2 MB). */
    public function storeSignature(Request $request, string $id)
    {
        $data = $request->validate(['signature' => 'required|file|mimes:png,jpg,jpeg|mimetypes:image/png,image/jpeg|max:2048'], [
            'signature.mimes' => 'صورة التوقيع يجب أن تكون PNG أو JPG.',
            'signature.mimetypes' => 'صورة التوقيع يجب أن تكون PNG أو JPG.',
            'signature.max' => 'حجم صورة التوقيع يجب ألا يتجاوز 2 ميغابايت.',
        ]);
        abort_unless(DB::table('signers')->where('id', $id)->exists(), 404);
        $extension = $data['signature']->getMimeType() === 'image/png' ? 'png' : 'jpg';
        $key = $data['signature']->storeAs('signatures', Str::uuid().'.'.$extension, 'local');
        abort_if($key === false, 500);

        $previous = $this->replaceSignature($id, $key);
        if ($previous !== null) {
            Storage::disk('local')->delete($previous);
        }

        return response()->json($this->present(DB::table('signers')->where('id', $id)
            ->first(['id', 'name', 'title', 'active', 'has_signature', 'signature_storage_key'])), 201);
    }

    public function destroySignature(string $id)
    {
        abort_unless(DB::table('signers')->where('id', $id)->exists(), 404);
        $previous = $this->replaceSignature($id, null);
        if ($previous !== null) {
            Storage::disk('local')->delete($previous);
        }

        return response()->noContent();
    }

    public function showSignature(string $id)
    {
        $key = DB::table('signers')->where('id', $id)->value('signature_storage_key');
        abort_if($key === null || ! Storage::disk('local')->exists($key), 404);

        return Storage::disk('local')->response($key, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function replaceSignature(string $id, ?string $key): ?string
    {
        return DB::transaction(function () use ($id, $key) {
            $previous = DB::table('signers')->where('id', $id)->lockForUpdate()->value('signature_storage_key');
            DB::table('signers')->where('id', $id)->update(['signature_storage_key' => $key, 'has_signature' => $key !== null]);

            return $previous;
        });
    }

    private function present(object $signer): array
    {
        return [
            'id' => $signer->id,
            'name' => $signer->name,
            'title' => $signer->title,
            'active' => (bool) $signer->active,
            'has_signature' => (bool) $signer->has_signature,
            'signature_url' => $signer->signature_storage_key
                ? url('/api/signers/'.$signer->id.'/signature').'?v='.substr(md5($signer->signature_storage_key), 0, 10)
                : null,
        ];
    }
}
