<?php
declare(strict_types=1);
namespace App\Controller\Api;

use App\Entity\RoomAdmission;
use App\Repository\RoomAdmissionRepository;
use App\Security\Nip98RequestAuthenticator;
use App\Service\Commerce\AdmissionCheckout;
use App\Service\Commerce\FreeRoomException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/admissions')]
final readonly class RoomAdmissionsController
{
    public function __construct(private Nip98RequestAuthenticator $auth, private RoomAdmissionRepository $admissions, private AdmissionCheckout $checkout, private LoggerInterface $logger) {}

    #[Route('', name: 'api_admissions_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        try { $buyer = $this->auth->authenticate($request); }
        catch (\InvalidArgumentException) { return $this->json(['error' => 'Invalid authorization'], 401); }
        catch (\Throwable) { return $this->json(['error' => 'Authentication unavailable'], 503); }
        $room = $request->query->get('room');
        if (!is_string($room) || !preg_match('/\A[1-9][0-9]{0,9}\z/', $room)) {
            return $this->json(['error' => 'A valid room is required'], 400);
        }
        try { return $this->json($this->present($this->checkout->initiate((int) $room, $buyer))); }
        catch (FreeRoomException) { return $this->json(['error' => 'Free room does not require checkout', 'reference_endpoint' => '/api/rooms/' . $room . '/cordn'], 409); }
        catch (\DomainException) { return $this->json(['error' => 'Room or merchant wallet is unavailable'], 404); }
        catch (\Throwable $e) {
            $this->logger->warning('Admission invoice creation failed', ['exception_class' => $e::class]);
            return $this->json(['error' => 'Checkout temporarily unavailable; restore the existing attempt before retrying'], 503);
        }
    }

    #[Route('', name: 'api_admissions_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        try { $buyer = $this->auth->authenticate($request); }
        catch (\InvalidArgumentException) { return $this->json(['error' => 'Invalid authorization'], 401); }
        catch (\Throwable) { return $this->json(['error' => 'Authentication unavailable'], 503); }
        return $this->json(['admissions' => array_map($this->present(...), $this->admissions->findForBuyer($buyer))]);
    }

    #[Route('/{id}', name: 'api_admissions_show', requirements: ['id' => '\\d+'], methods: ['GET'])]
    public function show(Request $request, int $id): JsonResponse
    {
        try { $buyer = $this->auth->authenticate($request); }
        catch (\InvalidArgumentException) { return $this->json(['error' => 'Invalid authorization'], 401); }
        catch (\Throwable) { return $this->json(['error' => 'Authentication unavailable'], 503); }
        $admission = $this->admissions->find($id);
        if (!$admission instanceof RoomAdmission || $admission->getBuyerPubkey() !== $buyer) { return $this->json(['error' => 'Admission not found'], 404); }
        return $this->json($this->present($admission));
    }

    /** @return array<string, mixed> */
    private function present(RoomAdmission $admission): array
    {
        $paid = in_array($admission->getPaymentStatus(), ['settled', 'duplicate_settled'], true);
        $showInvoice = $admission->getPaymentStatus() === 'pending'
            && $admission->getExpiresAt() !== null && $admission->getExpiresAt()->getTimestamp() > time();
        if ($showInvoice) {
            foreach ($this->admissions->findPaidByBuyer($admission->getBuyerPubkey()) as $prior) {
                if ($prior->getRoom()->getId() === $admission->getRoom()->getId()) {
                    $showInvoice = false;
                    break;
                }
            }
        }
        $result = ['id' => $admission->getId(), 'listing_coordinate' => $admission->getRoom()->getListingCoordinate(),
            'price_sats' => $admission->getPriceSats(), 'admission_terms' => $admission->getRoom()->getAdmissionTerms(), 'payment_status' => $admission->getPaymentStatus(),
            'fulfilment_status' => $admission->getFulfilmentStatus(),
            'invoice' => $showInvoice ? $admission->getInvoice() : null,
            'expires_at' => $admission->getExpiresAt()?->format(DATE_ATOM), 'settled_at' => $admission->getSettledAt()?->format(DATE_ATOM)];
        if ($paid) { $result['group_reference'] = $admission->getRoom()->getGroupReference(); }
        return $result;
    }

    /** @param array<string, mixed> $data */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store', 'Vary' => 'Authorization']);
    }
}
