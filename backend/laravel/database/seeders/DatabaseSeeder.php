<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $puroks = [
            ['panaghiusa', 'Panaghiusa'], ['mauswagon', 'Mauswagon'],
            ['countryhomes', 'Country Homes'], ['sanisidro', 'San Isido'],
            ['santonino', 'Santo Niño'], ['tahimik', 'Tahimik'],
            ['bayanihan', 'Bayanihan'], ['pagasa', 'Pag-Asa'],
            ['pagibig', 'Pag-Ibig'], ['acacia', 'Acacia'],
            ['pobmatanao', 'Pob Matanao'], ['malinawon', 'Maliwanon'],
            ['mahayahay', 'Mahayahay'], ['santoninovillage', 'Santo Niño Village'],
            ['sampaguita', 'Sampaguita'],
        ];

        foreach ($puroks as [$key, $name]) {
            \Illuminate\Support\Facades\DB::table('puroks')->updateOrInsert(
                ['purok_key' => $key],
                ['name' => $name, 'status' => 'active'],
            );
        }
    }
}
