<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use SyliusGutenbrPlugin\Entity\GutenbrGenerationAttempt;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMINISTRATION_ACCESS')]
final class GutenbrAttemptController extends AbstractController
{
    #[Route('/gutenbr-attempts', name: 'gutenbr_attempt_index', methods: ['GET'])]
    public function index(EntityManagerInterface $entityManager): Response
    {
        return $this->render('@SyliusGutenbrPlugin/admin/gutenbr_generation/attempts.html.twig', [
            'attempts' => $entityManager->getRepository(GutenbrGenerationAttempt::class)->findBy([], ['id' => 'DESC']),
        ]);
    }
}
