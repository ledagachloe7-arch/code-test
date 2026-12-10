<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EtapeResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'circuit_id' => $this->circuit_id,
            'code' => $this->code,
            'libelle' => $this->libelle,
            'type_etape' => $this->type_etape,
            'ordre' => $this->ordre ?? 0,
            'auto_advance' => (bool) ($this->auto_advance ?? false),
            'est_initiale' => (bool) ($this->est_initiale ?? false),
            'est_finale' => (bool) ($this->est_finale ?? false),
            'statut_id' => $this->statut_id,
            'statut_libelle' => $this->statut_libelle,
            'roles' => $this->roles,
            'statut' => new StatutResource($this->whenLoaded('statut')), // clé étrangere, donc toute une resource
            'pieces' => PieceJustificativeResource::collection($this->whenLoaded('pieces')),
            // Dates
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
