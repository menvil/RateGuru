<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('creates rating groups table with required columns', function () {
    expect(Schema::hasTable('rating_groups'))->toBeTrue();
    expect(Schema::hasColumns('rating_groups', [
        'id',
        'key',
        'label',
        'description',
        'is_active',
        'sort_order',
        'created_at',
        'updated_at',
    ]))->toBeTrue();
});

it('uses rating group defaults', function () {
    $id = DB::table('rating_groups')->insertGetId([
        'key' => 'type',
        'label' => 'Type',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $group = DB::table('rating_groups')->find($id);

    expect($group)->sort_order->toBe(0);

    expect((bool) $group->is_active)->toBeTrue();
});

it('requires unique rating group keys', function () {
    DB::table('rating_groups')->insert([
        'key' => 'type',
        'label' => 'Type',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => DB::table('rating_groups')->insert([
        'key' => 'type',
        'label' => 'Another Type',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('keeps no range of active options on a group: every group takes two to fifteen', function () {
    // SQLite keeps the columns a CHECK reads, read by nothing (the migration dropping the range).
    expect(Schema::hasColumn('rating_groups', 'min_options') || Schema::hasColumn('rating_groups', 'max_options'))
        ->toBe(DB::getDriverName() === 'sqlite');
});
