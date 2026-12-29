<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Controller;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\RevertException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Revert\RevertPlan;
use DH\AuditorBundle\Tests\Controller\RevertControllerTest;
use DH\AuditorBundle\Viewer\ActionReverts;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Revert of an action from its page ("viewer.revert_role"): what it would do, then the revert once confirmed.
 *
 * @see RevertControllerTest
 */
final readonly class RevertController
{
    public const string ROUTE = 'dh_auditor_revert_transaction';

    /**
     * Id of the CSRF token, and type of the flash message.
     */
    public const string ID = 'dh_auditor_revert';

    public function __construct(
        private Environment $environment,
        private ActionReverts $reverts,
        private CsrfTokenManagerInterface $csrfTokenManager,
        private UrlGeneratorInterface $urlGenerator,
        private TranslatorInterface $translator,
    ) {}

    /**
     * The plan is computed again when it is confirmed: what is written is what the user saw, or nothing.
     */
    #[Route(path: '/audit/transaction/{hash}/revert', name: self::ROUTE, methods: ['GET', 'POST'])]
    public function revertAction(Request $request, Reader $reader, string $hash): Response
    {
        if (!$this->reverts->isGranted()) {
            throw new AccessDeniedException('You are not allowed to revert actions.');
        }

        /** @var array<string, list<Entry>> $visible */
        $visible = $reader->getAuditsByTransactionId($hash);
        if ([] === $visible) {
            throw new NotFoundHttpException('Action not found.');
        }

        if (!$this->reverts->isRevertible($hash, $visible)) {
            throw new AccessDeniedException('This action cannot be reverted: a part of it is hidden from you, or its audit entries have the format of an older version.');
        }

        $isConfirmed = $request->isMethod('POST');
        $parameters = $isConfirmed ? $request->request : $request->query;
        $strategy = ConflictStrategy::tryFrom($parameters->getString('conflict', ConflictStrategy::Refuse->value))
            ?? throw new BadRequestHttpException(\sprintf('The "conflict" parameter must be one of: %s.', implode(', ', array_column(ConflictStrategy::cases(), 'value'))));

        if ($isConfirmed && !$this->csrfTokenManager->isTokenValid(new CsrfToken(self::ID, $parameters->getString('_token')))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        try {
            $plan = $this->reverts->plan($hash, $strategy);
            if (!$isConfirmed) {
                return $this->page($reader, $hash, $strategy, $plan);
            }

            if ($plan->isExecutable() && hash_equals($this->reverts->fingerprint($plan), $parameters->getString('plan'))) {
                $this->reverts->revert($hash, $strategy);

                return $this->success($request, $hash);
            }
        } catch (RevertException $revertException) {
            // refused by the database, or changed between the two readings
            $plan = $revertException->plan;
        } catch (InvalidArgumentException $invalidArgumentException) {
            return $this->page($reader, $hash, $strategy, null, $invalidArgumentException->getMessage());
        }

        return $this->page($reader, $hash, $strategy, $plan, isChanged: true);
    }

    private function success(Request $request, string $hash): RedirectResponse
    {
        $session = $request->hasSession() ? $request->getSession() : null;
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add(self::ID, $this->translator->trans('audit.revert.done', [], 'auditor'));
        }

        return new RedirectResponse($this->urlGenerator->generate('dh_auditor_show_transaction_stream', ['hash' => $hash]), Response::HTTP_SEE_OTHER);
    }

    /**
     * @param null|string $error     why there is no plan
     * @param bool        $isChanged whether the revert was confirmed, and not done
     */
    private function page(Reader $reader, string $hash, ConflictStrategy $strategy, ?RevertPlan $plan, ?string $error = null, bool $isChanged = false): Response
    {
        $notices = $plan->notices ?? [];
        $overwritten = ConflictStrategy::Overwrite === $strategy
            ? array_values(array_filter($notices, static fn (Obstacle $notice): bool => ObstacleKind::Conflict === $notice->kind))
            : [];
        $notices = array_values(array_filter($notices, static fn (Obstacle $notice): bool => !\in_array($notice, $overwritten, true)));

        return new Response($this->environment->render('@DHAuditor/Audit/revert.html.twig', [
            'hash' => $hash,
            'strategy' => $strategy->value,
            'strategies' => array_column(ConflictStrategy::cases(), 'value'),
            'operations' => $plan instanceof RevertPlan ? $this->reverts->operations($plan) : [],
            'obstacles' => $plan instanceof RevertPlan ? $this->reverts->obstacles($plan->obstacles, $reader) : [],
            'overwritten' => $this->reverts->obstacles($overwritten, $reader),
            'notices' => $this->reverts->obstacles($notices, $reader),
            'fingerprint' => $plan instanceof RevertPlan && $plan->isExecutable() ? $this->reverts->fingerprint($plan) : null,
            'token' => $this->csrfTokenManager->getToken(self::ID)->getValue(),
            'error' => $error,
            'isChanged' => $isChanged,
        ]), $isChanged || null !== $error ? Response::HTTP_CONFLICT : Response::HTTP_OK);
    }
}
