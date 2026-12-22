<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Herbal extends Model
{
    protected $appends = ['is_toxic'];

    protected $guarded = ['id'];

    protected $casts = [
        'reference_images' => 'array',
    ];

    public function getReferenceImagesAttribute($value): array
    {
        $decoded = is_array($value) ? $value : json_decode((string) $value, true);
        if (!is_array($decoded)) {
            return [];
        }
        $clean = [];
        foreach ($decoded as $url) {
            $u = trim((string) $url);
            if ($u !== '' && str_starts_with($u, 'https://')) {
                $clean[] = $u;
            }
        }
        return array_slice(array_values(array_unique($clean)), 0, 3);
    }

    public function references(): HasMany
    {
        return $this->hasMany(ScientificReference::class, 'herbal_id');
    }

    public function getIsToxicAttribute(): bool
    {
        $s = strtolower(trim((string) ($this->attributes['scientific_name'] ?? '')));
        $n = strtolower(trim((string) ($this->attributes['name'] ?? '')));

        if ((str_starts_with($s, 'vitis ') || str_contains($n, 'anggur') || str_contains($n, 'grape')) && !str_contains($s, 'menispermum') && !str_contains($s, 'parthenocissus')) {
            return false;
        }

        $safeSpeciesPrefixes = [
            'amaranthus tricolor', 'amaranthus dubius', 'amaranthus spinosus',
            'alternanthera sissoo', 'moringa oleifera', 'tamarindus indica',
            'curcuma mangga', 'zingiber officinale', 'boesenbergia rotunda',
            'alpinia purpurata', 'piper betle', 'peperomia pellucida',
            'tagetes erecta', 'cosmos caudatus', 'anredera cordifolia',
            'manihot esculenta', 'cnidoscolus aconitifolius',
        ];
        foreach ($safeSpeciesPrefixes as $safePrefix) {
            if (str_starts_with($s, $safePrefix)) {
                return false;
            }
        }

        if (!empty($this->attributes['is_toxic'])) {
            return true;
        }

        $identityText = strtolower(trim(
            ($this->attributes['name'] ?? '') . ' ' .
            ($this->attributes['scientific_name'] ?? '') . ' ' .
            ($this->attributes['local_name'] ?? '')
        ));

        $warningText = strtolower(trim((string) ($this->attributes['safety_warning'] ?? '')));
        $warningText = str_replace(['tidak beracun', 'bukan tanaman beracun', 'tidak bersifat toksik'], '', $warningText);

        if (str_contains($warningText, 'peringatan tanaman beracun') || str_contains($warningText, 'tanaman beracun')) {
            return true;
        }

        $toxicPatterns = [
            'beracun', 'toksik',
            'phytolacca', 'pokeweed',
            'abrus precatorius', 'saga rambat', 'saga telik',
            'datura', 'kecubung',
            'brugmansia', 'bunga terompet',
            'ricinus communis', 'jarak kepyar', 'jarak kaliki',
            'jatropha', 'jarak pagar', 'jarak tintir',
            'nerium oleander', 'oleander',
            'cerbera', 'bintaro',
            'dioscorea hispida', 'gadung',
            'euphorbia tirucalli', 'patah tulang',
            'catharanthus roseus', 'tapak dara',
            'lantana camara', 'tembelekan',
            'dieffenbachia', 'sri rejeki',
            'strychnos', 'bidara laut',
            'atropa', 'belladonna',
            'conium', 'hemlock',
            'aconitum', 'digitalis',
            'thevetia', 'ginje',
            'excoecaria agallocha', 'buta-buta',
            'antiaris toxicaria', 'upas',
        ];

        foreach ($toxicPatterns as $pattern) {
            if (str_contains($identityText, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
