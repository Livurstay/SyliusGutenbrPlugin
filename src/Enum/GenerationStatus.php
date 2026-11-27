<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Enum;

enum GenerationStatus: string
{
    case Pending = 'pending';       // demandée, en attente de réponse
    case Generated = 'generated';   // résultat reçu, à relire
    case Accepted = 'accepted';     // validé par l'utilisateur
    case Rejected = 'rejected';
    case Applied = 'applied';       // écrit dans la fiche à l'enregistrement
    case Failed = 'failed';
}
