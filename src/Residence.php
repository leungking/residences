<?php

namespace Hooey\Residences;

use Flarum\Database\AbstractModel;

class Residence extends AbstractModel
{
    protected $table = 'hooey_residences';

    public $timestamps = true;

    protected $casts = [
        'forecast_area' => 'float',
        'inner_area' => 'float',
        'shared_area' => 'float',
        'unit_price' => 'float',
        'sale_total_price' => 'float',
    ];

    protected $fillable = [
        'community', 'building', 'unit', 'room_no', 'layout_name',
        'forecast_area', 'inner_area', 'shared_area',
        'unit_price', 'sale_total_price', 'remark',
    ];

    public function memberships()
    {
        return $this->hasMany(ResidenceMembership::class, 'residence_id');
    }

    public function label(): string
    {
        return $this->community.$this->building.$this->unit.$this->room_no;
    }

    public function toApiArray(): array
    {
        return [
            'id' => (int) $this->id,
            'community' => $this->community,
            'building' => $this->building,
            'unit' => $this->unit,
            'room_no' => $this->room_no,
            'label' => $this->label(),
        ];
    }
}
