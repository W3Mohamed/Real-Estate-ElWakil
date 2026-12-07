<?php

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/assistant')]
#[IsGranted('ROLE_ADMIN')]
class AssistantController extends AbstractController
{
    #[Route('', name: 'app_admin_assistant', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('admin/assistant/index.html.twig');
    }

    #[Route('/message', name: 'app_admin_assistant_message', methods: ['POST'])]
    public function message(Request $request, CsrfTokenManagerInterface $csrfTokenManager): JsonResponse
    {
        $csrfToken = $request->headers->get('X-CSRF-Token');
        if (!is_string($csrfToken) || !$csrfTokenManager->isTokenValid(new CsrfToken('assistant_message', $csrfToken))) {
            return $this->json(['error' => 'Jeton CSRF invalide.'], Response::HTTP_FORBIDDEN);
        }

        try {
            $payload = json_decode($request->getContent(), false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->json(['error' => 'Le contenu JSON est invalide.'], Response::HTTP_BAD_REQUEST);
        }

        if (!$payload instanceof \stdClass || !isset($payload->message) || !is_string($payload->message)) {
            return $this->json(['error' => 'Un message valide est requis.'], Response::HTTP_BAD_REQUEST);
        }

        $message = $payload->message;
        if (trim($message) === '') {
            return $this->json(['error' => 'Le message ne peut pas être vide.'], Response::HTTP_BAD_REQUEST);
        }

        $characterCount = preg_match_all('/./us', $message);
        if ($characterCount === false || $characterCount > 1000) {
            return $this->json(['error' => 'Le message ne peut pas dépasser 1000 caractères.'], Response::HTTP_BAD_REQUEST);
        }

        $response = ['message' => $message];
        if (stripos($message, 'tableau') !== false) {
            $response['table'] = [
                'columns' => ['Bien', 'Prix'],
                'rows' => [
                    ['Appartement', '12 000 000 DA'],
                    ['Villa', '25 000 000 DA'],
                ],
            ];
        }

        return $this->json($response);
    }
}
