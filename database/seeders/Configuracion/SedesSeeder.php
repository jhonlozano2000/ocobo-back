<?php

namespace Database\Seeders\Configuracion;

use Faker\Factory as Faker;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SedesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (app()->environment('production')) {
            return;
        }

        $faker = Faker::create();
        for ($i = 0; $i < 1; $i++) {
            DB::table('config_sedes')->insert([
                'nombre' => $faker->name,
                'codigo' => $faker->unique()->word,
                'direccion' => $faker->address,
                'telefono' => $faker->phoneNumber,
                'email' => $faker->email,
                'ubicacion' => $faker->address,
            ]);
        }
    }
}
