<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TeacherResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'teacher_number' => $this->teacher_number,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'status' => $this->status,
        ];
    }
}
