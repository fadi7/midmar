<?php

namespace App\Http\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The record tag vocabulary (وسوم المعاملات), separate from organization tags. */
class RecordTagController extends Controller
{
    public function index()
    {
        return DB::table('record_tags')->orderBy('name')->get(['id', 'name']);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:150']);
        $data['name'] = trim($data['name']);
        try {
            $id = DB::table('record_tags')->insertGetId(['name' => $data['name']]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'هذا الوسم موجود بالفعل.']);
        }

        return response()->json(['id' => $id, 'name' => $data['name']], 201);
    }
}
