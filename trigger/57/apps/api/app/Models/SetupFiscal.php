<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SetupFiscal extends Model
{
    protected $table = 'setups_fiscais';

    protected $fillable = [
        'status',
        'vigente_de',
        'vigente_ate',
        'crt',
        'operacao',
        'nat_op',
        'cfop_interna',
        'cfop_interestadual',
        'csosn',
        'cst_icms',
        'icms_modo',
        'aliquota_icms_interna',
        'aliquota_icms_interestadual',
        'base_legal_icms',
        'cst_pis',
        'cst_cofins',
        'pis_cofins_modo',
        'aliquota_pis',
        'aliquota_cofins',
        'ipi_modo',
        'cst_ipi',
        'c_enq',
        'aliquota_ipi',
        'cst_cbs',
        'cclass_trib',
        'aliquota_cbs',
        'c_ativ_sn',
        'aliquota_ibs_sn',
        'aliquota_cbs_sn',
        'ativado_em',
    ];

    protected function casts(): array
    {
        return [
            'crt' => 'integer',
            'vigente_de' => 'date',
            'vigente_ate' => 'date',
            'aliquota_icms_interna' => 'decimal:4',
            'aliquota_icms_interestadual' => 'decimal:4',
            'aliquota_pis' => 'decimal:4',
            'aliquota_cofins' => 'decimal:4',
            'aliquota_ipi' => 'decimal:4',
            'aliquota_cbs' => 'decimal:4',
            'aliquota_ibs_sn' => 'decimal:4',
            'aliquota_cbs_sn' => 'decimal:4',
            'ativado_em' => 'datetime',
        ];
    }
};
