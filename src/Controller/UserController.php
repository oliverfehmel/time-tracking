<?php

namespace App\Controller;

use App\Entity\ApiToken;
use App\Entity\OAuthGrant;
use App\Entity\ResetPasswordRequest;
use App\Entity\User;
use App\Form\UserCreateType;
use App\Form\UserEditType;
use App\Repository\ApiTokenRepository;
use App\Repository\OAuthGrantRepository;
use App\Repository\UserRepository;
use App\Security\ApiTokenManager;
use App\Security\OAuth\OAuthServer;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/users', name: '_admin_users_')]
final class UserController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(UserRepository $repo): Response
    {
        $users = $repo->findBy([], ['name' => 'ASC']);

        return $this->render('admin/user/index.html.twig', [
            'users' => $users,
        ]);
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $em,
        UserPasswordHasherInterface $hasher
    ): Response {
        $user = new User();

        $form = $this->createForm(UserCreateType::class, $user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var string $plainPassword */
            $plainPassword = (string) $form->get('plainPassword')->getData();

            $user->setPassword($hasher->hashPassword($user, $plainPassword));

            $em->persist($user);
            $em->flush();

            $this->addFlash('success', 'flash.user_created');

            return $this->redirectToRoute('_admin_users_index');
        }

        return $this->render('admin/user/new.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route('/{id<\d+>}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(
        User $user,
        Request $request,
        EntityManagerInterface $em,
        UserPasswordHasherInterface $hasher,
        ApiTokenRepository $tokenRepo,
        OAuthGrantRepository $grantRepo,
        TranslatorInterface $translator,
        #[CurrentUser] User $currentUser,
    ): Response {
        $form = $this->createForm(UserEditType::class, $user);
        $form->handleRequest($request);

        // Admins cannot lock themselves out of the admin area
        if ($form->isSubmitted() && $user->getId() === $currentUser->getId() && !in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            $form->get('roles')->addError(new FormError($translator->trans('user.cannot_demote_self', [], 'validators')));
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $plainPassword = $form->get('plainPassword')->getData();

            if (is_string($plainPassword) && trim($plainPassword) !== '') {
                $user->setPassword($hasher->hashPassword($user, $plainPassword));
            }

            $em->flush();

            $this->addFlash('success', 'flash.user_saved');

            return $this->redirectToRoute('_admin_users_index');
        }

        if ($form->isSubmitted()) {
            // The form wrote the rejected values into the entity. Editing yourself, that is the user of the session,
            // which would then be stored with them (a changed e-mail logs the admin out), so discard them.
            $em->refresh($user);
        }

        return $this->render('admin/user/edit.html.twig', [
            'user'      => $user,
            'form'      => $form,
            'apiTokens'   => $tokenRepo->findForUser($user),
            'oauthGrants' => $grantRepo->findForUser($user),
        ]);
    }

    /**
     * Admins can disconnect any user's MCP apps.
     */
    #[Route('/oauth-grants/{id<\d+>}/revoke', name: 'oauth_grant_revoke', methods: ['POST'])]
    public function revokeOAuthGrant(OAuthGrant $grant, Request $request, OAuthServer $server): Response
    {
        $userId = $grant->getUser()->getId();

        if (!$this->isCsrfTokenValid('revoke_oauth_grant_' . $grant->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'flash.invalid_csrf');
            return $this->redirectToRoute('_admin_users_edit', ['id' => $userId]);
        }

        $server->revokeGrant($grant);
        $this->addFlash('success', 'oauth.connections.revoked');

        return $this->redirectToRoute('_admin_users_edit', ['id' => $userId]);
    }

    /**
     * Admins can revoke any user's API token (but not create tokens for others).
     */
    #[Route('/api-tokens/{id<\d+>}/revoke', name: 'api_token_revoke', methods: ['POST'])]
    public function revokeApiToken(ApiToken $token, Request $request, ApiTokenManager $tokenManager): Response
    {
        $userId = $token->getUser()->getId();

        if (!$this->isCsrfTokenValid('revoke_api_token_' . $token->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'flash.invalid_csrf');
            return $this->redirectToRoute('_admin_users_edit', ['id' => $userId]);
        }

        $tokenManager->revoke($token);
        $this->addFlash('success', 'api_token.revoked');

        return $this->redirectToRoute('_admin_users_edit', ['id' => $userId]);
    }

    #[Route('/{id<\d+>}/delete', name: 'delete', methods: ['POST'])]
    public function delete(
        User $user,
        Request $request,
        EntityManagerInterface $em,
        #[CurrentUser] User $currentUser,
    ): Response {
        if ($user->getId() === $currentUser->getId()) {
            $this->addFlash('error', 'user.cannot_delete_self');
            return $this->redirectToRoute('_admin_users_index');
        }

        $token = (string) $request->request->get('_token');

        if (!$this->isCsrfTokenValid('delete_user_'.$user->getId(), $token)) {
            $this->addFlash('error', 'flash.invalid_csrf');
            return $this->redirectToRoute('_admin_users_index');
        }

        try {
            $em->wrapInTransaction(static function (EntityManagerInterface $em) use ($user): void {
                // Pending password resets would block the delete, but carry no data worth keeping
                $em->createQuery('DELETE FROM ' . ResetPasswordRequest::class . ' r WHERE r.user = :user')
                    ->setParameter('user', $user)
                    ->execute();
                $em->remove($user);
            });
        } catch (ForeignKeyConstraintViolationException) {
            // Recorded data of the user, or absence requests of others the user decided as admin
            $this->addFlash('error', 'user.delete_has_data');
            return $this->redirectToRoute('_admin_users_index');
        }

        $this->addFlash('success', 'flash.user_deleted');

        return $this->redirectToRoute('_admin_users_index');
    }
}
