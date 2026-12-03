<?php

namespace App\Filament\Admin\Resources\OutletResource\Pages;

use App\Filament\Admin\Resources\OutletResource;
use App\Models\Outlet;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class CreateOutlet extends CreateRecord
{
    protected static string $resource = OutletResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        Outlet::ensureLocationColumn();

        try {
            return static::getModel()::create($data);
        } catch (QueryException $e) {
            if ($e->getCode() === '23505' && str_contains($e->getMessage(), 'outlets_pkey')) {
                DB::statement("SELECT setval(pg_get_serial_sequence('outlets', 'id'), COALESCE((SELECT MAX(id) FROM outlets), 1), true)");

                return static::getModel()::create($data);
            }

            throw $e;
        }
    }
}
