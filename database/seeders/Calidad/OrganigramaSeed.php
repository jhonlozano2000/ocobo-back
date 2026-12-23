<?php

namespace Database\Seeders\Calidad;

use App\Models\Calidad\CalidadOrganigrama;
use Illuminate\Database\Seeder;

class OrganigramaSeed extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $dependenciaJunta = CalidadOrganigrama::firstOrCreate(['tipo' => 'Dependencia', 'nom_organico' => 'JUNTA DIRECTIVA', 'cod_organico' => '']);
        $dependenciaRevisoria = CalidadOrganigrama::firstOrCreate(['tipo' => 'Dependencia', 'nom_organico' => 'REVISORIA FISCA', 'cod_organico' => '', 'parent' => $dependenciaJunta->id]);

        $dependenciaGerencia = CalidadOrganigrama::firstOrCreate(['tipo' => 'Dependencia', 'nom_organico' => 'GERENCIA', 'cod_organico' => '100', 'parent' => $dependenciaJunta->id]);
        $dependenciaAsesoJuri = CalidadOrganigrama::firstOrCreate(['tipo' => 'Dependencia', 'nom_organico' => 'SESSORIA JURIDICA', 'cod_organico' => 'GRE', 'parent' => $dependenciaGerencia->id]);
        $dependenciaComiteTecnico = CalidadOrganigrama::firstOrCreate(['tipo' => 'Dependencia', 'nom_organico' => 'COMITÉ TECNICO', 'cod_organico' => 'GRE', 'parent' => $dependenciaGerencia->id]);
        $dependenciaControlInter = CalidadOrganigrama::firstOrCreate(['tipo' => 'Dependencia', 'nom_organico' => 'CONTRO INTERNO', 'cod_organico' => 'GRE', 'parent' => $dependenciaGerencia->id]);
        $dependenciaPlaneacion = CalidadOrganigrama::firstOrCreate(['tipo' => 'Dependencia', 'nom_organico' => 'PLANEACIÓN', 'cod_organico' => 'GRE', 'parent' => $dependenciaGerencia->id]);
        $dependenciaOAUsuarios = CalidadOrganigrama::firstOrCreate(['tipo' => 'Dependencia', 'nom_organico' => 'O A USUARIOS', 'cod_organico' => 'GRE', 'parent' => $dependenciaGerencia->id]);

        CalidadOrganigrama::create(['tipo' => 'Oficina', 'nom_organico' => 'ASESORÍA JURÍDICA', 'cod_organico' => 'AJU', 'parent' => $dependenciaGerencia->id]);
        CalidadOrganigrama::create(['tipo' => 'Oficina', 'nom_organico' => 'ATENCIÓN AL USUARIO', 'cod_organico' => 'ATU', 'parent' => $dependenciaGerencia->id]);
        CalidadOrganigrama::create(['tipo' => 'Oficina', 'nom_organico' => 'CONTROL INTERNO', 'cod_organico' => 'COI', 'parent' => $dependenciaGerencia->id]);
        CalidadOrganigrama::create(['tipo' => 'Oficina', 'nom_organico' => 'SUBDIRECCION OPERATIVA', 'cod_organico' => 'PLA', 'parent' => $dependenciaGerencia->id]);
        CalidadOrganigrama::create(['tipo' => 'Oficina', 'nom_organico' => 'AMBULATORIO', 'cod_organico' => 'PLA', 'parent' => $dependenciaGerencia->id]);
        CalidadOrganigrama::create(['tipo' => 'Oficina', 'nom_organico' => 'PLANEACION', 'cod_organico' => 'PLA', 'parent' => $dependenciaGerencia->id]);

        $dependenciaSubdirOpera = CalidadOrganigrama::firstOrCreate(['tipo' => 'Dependencia', 'nom_organico' => 'SUBDIRECCION OPERATIVA', 'cod_organico' => 'SDO', 'parent' => $dependenciaGerencia->id]);
        CalidadOrganigrama::create(['tipo' => 'Oficina', 'nom_organico' => 'AMBULATORIO', 'cod_organico' => 'AMB', 'parent' => $dependenciaSubdirOpera->id]);
        CalidadOrganigrama::create(['tipo' => 'Oficina', 'nom_organico' => 'APOYO DIAGNOSTICO Y TERAPEUTICO', 'cod_organico' => 'ADT', 'parent' => $dependenciaSubdirOpera->id]);
        CalidadOrganigrama::create(['tipo' => 'Oficina', 'nom_organico' => 'CALIDAD', 'cod_organico' => 'CLD', 'parent' => $dependenciaSubdirOpera->id]);
        CalidadOrganigrama::create(['tipo' => 'Oficina', 'nom_organico' => 'URGENCIAS', 'cod_organico' => 'URC', 'parent' => $dependenciaSubdirOpera->id]);
        CalidadOrganigrama::create(['tipo' => 'Oficina', 'nom_organico' => 'INTERNACION', 'cod_organico' => 'INT', 'parent' => $dependenciaSubdirOpera->id]);
    }
}
