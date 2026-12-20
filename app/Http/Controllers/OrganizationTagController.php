<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreOrganizationTagRequest;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrganizationTagController extends Controller
{
    public function index()
    {
        return DB::table('organization_tags')->orderBy('name')->get(['id', 'name']);
    }

    public function store(StoreOrganizationTagRequest $request)
    {
        try {
            $id = DB::table('organization_tags')->insertGetId($request->validated());
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'هذا الوسم موجود بالفعل.']);
        }

        return response()->json(['id' => $id], 201);
    }
}
