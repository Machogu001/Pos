<?php

namespace App\Services;

use App\AdminSetting;
use App\Exceptions\BusinessCentralResponseException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class BusinessCentralClient
{
    /**
     * Rendering and transferring invoice report PDFs regularly takes longer
     * than regular API calls (BC renders the report, then streams it base64
     * encoded), so PDF operations use a longer HTTP timeout.
     */
    protected const PDF_TIMEOUT = 300;

    /**
     * Guards against recursing into the company re-resolution while it is
     * already reading the companies collection.
     */
    protected bool $refreshingCompanyId = false;

    public function __construct(protected AdminSetting $settings)
    {
    }

    public function getCollection(string $resource, array $query = [], ?string $absoluteUrl = null): array
    {
        try {
            return $this->fetchCollection($resource, $query, $absoluteUrl);
        } catch (RuntimeException $exception) {
            $staleCompanyId = trim((string) $this->settings->business_central_company_id);
            if (! $this->refreshStaleCompanyId($exception)) {
                throw $exception;
            }
            if ($absoluteUrl !== null) {
                $absoluteUrl = str_ireplace(
                    [$staleCompanyId, rawurlencode($staleCompanyId)],
                    rawurlencode((string) $this->settings->business_central_company_id),
                    $absoluteUrl
                );
            }

            return $this->fetchCollection($resource, $query, $absoluteUrl);
        }
    }

    protected function fetchCollection(string $resource, array $query = [], ?string $absoluteUrl = null): array
    {
        $rows = [];
        $url = $absoluteUrl ?: $this->resourceUrl($resource);

        do {
            $response = $this->request()->retry(2, 300, null, false)->get($url, $query);
            $this->ensureSuccessful($response, 'read '.$resource);
            $envelope = $response->object();
            $data = $response->json();
            if (! is_object($envelope) || ! isset($envelope->value) || ! is_array($envelope->value)
                || ! is_array($data)) {
                throw new RuntimeException('Business Central returned an invalid JSON collection while reading '.$resource.'.');
            }
            $rows = array_merge($rows, $data['value']);
            $url = $data['@odata.nextLink'] ?? null;
            if ($url !== null && (! is_string($url) || trim($url) === '')) {
                throw new RuntimeException('Business Central returned an invalid next page link while reading '.$resource.'.');
            }
            $query = [];
        } while ($url);

        return $rows;
    }

    /**
     * Recreating or restoring a BC company keeps its name but changes its
     * GUID, which breaks every stored company reference at once. When BC
     * reports the stored company GUID as unknown, re-resolve the company by
     * its stored name (or the only company on the server) and persist the
     * fresh GUID so synchronization heals without manual reconfiguration.
     */
    protected function refreshStaleCompanyId(RuntimeException $exception): bool
    {
        if ($this->refreshingCompanyId) {
            return false;
        }
        $message = $exception->getMessage();
        if (stripos($message, 'company') === false || stripos($message, 'does not exist') === false) {
            return false;
        }
        $staleId = trim((string) $this->settings->business_central_company_id);
        if ($staleId === '') {
            return false;
        }

        $this->refreshingCompanyId = true;
        try {
            $companies = $this->companies();
        } catch (Throwable $companiesException) {
            return false;
        } finally {
            $this->refreshingCompanyId = false;
        }

        $storedName = trim((string) $this->settings->business_central_company_name);
        $match = null;
        foreach ($companies as $company) {
            $name = trim((string) ($company['name'] ?? ''));
            if ($storedName !== '' && strcasecmp($name, $storedName) === 0) {
                $match = $company;
                break;
            }
        }
        if ($match === null && $storedName === '' && count($companies) === 1) {
            $match = $companies[0];
        }

        $newId = trim((string) ($match['id'] ?? ''));
        if ($newId === '' || strcasecmp($newId, $staleId) === 0) {
            return false;
        }

        $this->settings->business_central_company_id = $newId;
        if ($this->settings->exists) {
            $this->settings->save();
        }
        Log::warning('The stored Business Central company GUID no longer exists; it was re-resolved by company name.', [
            'company_name' => $storedName,
            'stale_company_id' => $staleId,
            'new_company_id' => $newId,
        ]);

        return true;
    }

    public function companies(): array
    {
        $url = rtrim((string) $this->settings->business_central_api_url, '/').'/companies';

        return $this->getCollection('companies', [
            '$select' => 'id,name,displayName',
        ], $url);
    }

    public function salesInvoicePdf(string $invoiceId): string
    {
        $invoiceId = trim($invoiceId, "{} \t\n\r\0\x0B");
        $resource = 'salesInvoices('.rawurlencode($invoiceId).')/pdfDocument';
        $response = $this->request(self::PDF_TIMEOUT)->get($this->resourceUrl($resource));
        $this->ensureSuccessful($response, 'read sales invoice PDF');

        if (str_starts_with((string) $response->header('Content-Type'), 'application/pdf')) {
            return $response->body();
        }

        $data = $response->json();
        $document = is_array($data['value'] ?? null)
            ? ($data['value'][0] ?? [])
            : $data;
        $contentUrl = $document['pdfDocumentContent@odata.mediaReadLink']
            ?? $document['content@odata.mediaReadLink']
            ?? null;
        if (empty($contentUrl)) {
            throw new RuntimeException('Business Central returned no PDF content link for this sales invoice.');
        }

        $contentResponse = $this->request(self::PDF_TIMEOUT)->get($contentUrl);
        $this->ensureSuccessful($contentResponse, 'download sales invoice PDF');
        $pdf = $contentResponse->body();
        if ($pdf === '') {
            throw new RuntimeException('Business Central returned an empty sales invoice PDF.');
        }

        return $pdf;
    }

    public function post(string $resource, array $payload): array
    {
        $response = $this->request()->post($this->resourceUrl($resource), $payload);
        $this->ensureSuccessful($response, 'create '.$resource);

        return $response->json() ?: [];
    }

    public function postAbsolute(string $url, array $payload = []): array
    {
        $response = $this->request()->post($url, $payload);
        $this->ensureSuccessful($response, 'post Business Central document');

        return $response->json() ?: [];
    }

    public function delete(string $resource): bool
    {
        $response = $this->request()->delete($this->resourceUrl($resource));
        if ($response->successful()) {
            return true;
        }
        if ($response->status() === 404) {
            return false;
        }

        $this->ensureSuccessful($response, 'delete '.$resource);

        return false;
    }

    public function inventory(?string $locationCode = null): array
    {
        $url = str_replace(
            '{company_id}',
            rawurlencode((string) $this->settings->business_central_company_id),
            (string) $this->settings->business_central_inventory_url
        );

        if ($url === '') {
            return $this->getCollection('items', [
                '$select' => 'id,number,inventory,lastModifiedDateTime',
            ]);
        }

        $query = ['$select' => 'entryNo,itemNumber,locationCode,remainingQuantity,lastModifiedDateTime'];
        $locationCode = trim((string) ($locationCode ?: $this->settings->business_central_location_code));
        if ($locationCode !== '') {
            $query['$filter'] = "locationCode eq '".str_replace("'", "''", $locationCode)."' and remainingQuantity ne 0";
        }

        try {
            return $this->getCollection('posInventoryEntries', $query, $url);
        } catch (RuntimeException $exception) {
            // Manually published OData web services disappear when a BC
            // environment is rebuilt; the extension's API route registers
            // automatically, so retry there before giving up.
            try {
                $fallbackUrl = $this->bremacPosEntityUrl('posInventoryEntries');
            } catch (RuntimeException $fallbackException) {
                throw $exception;
            }
            if ($fallbackUrl === $url) {
                throw $exception;
            }
            $rows = $this->getCollection('posInventoryEntries', $query, $fallbackUrl);
            Log::warning('The configured Business Central inventory URL failed; inventory was read through the BreMac POS extension API instead.', [
                'configured_url' => $url,
                'fallback_url' => $fallbackUrl,
                'error' => mb_substr($exception->getMessage(), 0, 300),
            ]);

            return $rows;
        }
    }

    public function itemUnits(): array
    {
        return $this->getCollection('posItemUnits', [
            '$select' => 'id,itemNumber,code,qtyPerUnitOfMeasure,lastModifiedDateTime',
        ], $this->bremacPosEntityUrl('posItemUnits'));
    }

    public function salesPrices(): array
    {
        return $this->getCollection('posSalesPrices', [
            '$select' => 'id,itemNumber,salesTypeValue,salesCode,currencyCode,startingDate,endingDate,minimumQuantity,unitOfMeasureCode,variantCode,unitPrice,priceIncludesVat,vatBusinessPostingGroupPrice,allowLineDiscount,allowInvoiceDiscount',
        ], $this->bremacPosEntityUrl('posSalesPrices'));
    }

    public function priceListLines(): array
    {
        return $this->getCollection('posPriceListLines', [
            '$select' => 'id,priceListCode,lineNumber,sourceTypeValue,sourceNumber,parentSourceNumber,sourceId,sourceGroupValue,assetTypeValue,assetNumber,assetId,variantCode,currencyCode,startingDate,endingDate,minimumQuantity,unitOfMeasureCode,amountTypeValue,unitPrice,lineDiscountPercent,allowLineDiscount,allowInvoiceDiscount,priceIncludesVat,vatBusinessPostingGroupPrice,vatProductPostingGroup',
        ], $this->bremacPosEntityUrl('posPriceListLines'));
    }

    public function customerPriceContexts(): array
    {
        return $this->getCollection('posCustomerLocations', [
            '$select' => 'id,number,customerPriceGroup,billToCustomerNumber,allowLineDiscount',
        ], $this->bremacPosEntityUrl('posCustomerLocations'));
    }

    public function itemPromotions(): array
    {
        return $this->getCollection('posItemPromotions', [
            '$select' => 'id,number,allowBonus,gift',
        ], $this->bremacPosEntityUrl('posItemPromotions'));
    }

    public function itemBarcodes(): array
    {
        return $this->getCollection('posItemBarcodes', [
            '$select' => 'id,number,barCodeNo',
        ], $this->bremacPosEntityUrl('posItemBarcodes'));
    }

    /**
     * Customer numbers with their assigned BC Location Code, exposed by the
     * BreMac POS extension; the standard customers API has no location field.
     */
    public function customerLocations(): array
    {
        return $this->getCollection('posCustomerLocations', [
            '$select' => 'id,number,locationCode,lastModifiedDateTime',
        ], $this->bremacPosEntityUrl('posCustomerLocations'));
    }

    public function locationsWithBranchDimensions(): array
    {
        return $this->getCollection('posLocations', [
            '$select' => 'id,code,name,branchCode',
        ], $this->bremacPosEntityUrl('posLocations'));
    }

    public function customerInvoiceLedger(string $customerNumber, string $invoiceNumber): array
    {
        return $this->getCollection('posCustomerInvoiceLedgers', [
            '$filter' => "customerNumber eq '".str_replace("'", "''", $customerNumber)
                ."' and documentNumber eq '".str_replace("'", "''", $invoiceNumber)."'",
            '$select' => 'customerNumber,documentNumber,amount,remainingAmount,open',
        ], $this->bremacPosEntityUrl('posCustomerInvoiceLedgers'));
    }

    /**
     * Resolves the URL of a BreMac POS extension API entity set, preferring
     * the configured inventory URL's base and falling back to deriving the
     * custom API path from the standard api/v2.0 URL.
     */
    protected function bremacPosEntityUrl(string $entitySet): string
    {
        $inventoryUrl = (string) $this->settings->business_central_inventory_url;
        $url = preg_replace(
            '~/posInventoryEntries/?(?:\?.*)?$~i',
            '/'.$entitySet,
            $inventoryUrl
        );
        if (empty($url) || $url === $inventoryUrl) {
            $apiUrl = rtrim((string) $this->settings->business_central_api_url, '/');
            $customApiBase = preg_replace(
                '~/api/v2\.0$~i',
                '/api/bremac/pos/v1.0',
                $apiUrl
            );
            if (empty($customApiBase) || $customApiBase === $apiUrl) {
                throw new RuntimeException(
                    'The Business Central API URL must end with api/v2.0 to resolve '.$entitySet.'.'
                );
            }
            $url = $customApiBase.'/companies('
                .rawurlencode((string) $this->settings->business_central_company_id)
                .')/'.$entitySet;
        } else {
            $url = str_replace(
                '{company_id}',
                rawurlencode((string) $this->settings->business_central_company_id),
                $url
            );
        }
        if (empty($url)) {
            throw new RuntimeException(
                'The Business Central '.$entitySet.' URL could not be resolved.'
            );
        }

        return $url;
    }

    public function salespeople(): array
    {
        $url = trim((string) $this->settings->business_central_salespeople_url);
        if ($url !== '') {
            return $this->getCollection('salespeople', [], $url);
        }

        // The BreMac POS extension API registers automatically with the
        // extension, so it survives environment rebuilds that drop manually
        // published OData web services. Older extension versions without the
        // posSalespeople page fall back to the standard v2.0 collection.
        try {
            return $this->getCollection('posSalespeople', [
                '$select' => 'id,code,displayName,email,phoneNo,blocked,lastModifiedDateTime',
            ], $this->bremacPosEntityUrl('posSalespeople'));
        } catch (RuntimeException $e) {
            return $this->getCollection('salespeoplePurchasers', [
                '$select' => 'id,code,displayName,email,phoneNo,blocked',
            ]);
        }
    }

    public function hasSalesCodeunit(): bool
    {
        return trim((string) $this->settings->business_central_sales_codeunit_url) !== '';
    }

    public function saleGuardStatus(string $postingKey): array
    {
        return $this->callSalesCodeunit(
            'GetSaleGuardStatus',
            ['postingKeyText' => $postingKey],
            'inspect POS sale posting guard'
        );
    }

    public function releaseUnpostedSale(string $postingKey): array
    {
        return $this->callSalesCodeunit(
            'ReleaseUnpostedSale',
            ['postingKeyText' => $postingKey],
            'release the verified unposted POS sale'
        );
    }

    public function postSale(array $payload, bool $usePosLocation = false, bool $guarded = false): array
    {
        $lines = collect($payload['lines'] ?? []);
        $hasBonus = $lines->contains(fn ($line) => array_key_exists('bonusQuantity', $line));
        $requiresPricingProtocol = $hasBonus || $lines->contains(fn ($line) =>
            array_key_exists('expectedQtyPerUnit', $line) || array_key_exists('expectedBaseQuantity', $line));
        if ($requiresPricingProtocol && ! $guarded) {
            throw new RuntimeException($hasBonus
                ? 'Business Central bonus sales require guarded posting.'
                : 'Business Central priced sales require guarded posting.');
        }
        if ($guarded) {
            $payload['usePosLocation'] = $usePosLocation;

            return $this->callSalesCodeunit(
                $requiresPricingProtocol ? 'PostSaleV8' : 'PostSaleV7',
                ['saleJson' => json_encode($payload, JSON_THROW_ON_ERROR)],
                'post guarded POS sale',
                120
            );
        }

        if (! empty($payload['validateVat'])) {
            $payload['usePosLocation'] = $usePosLocation;

            return $this->callSalesCodeunit(
                'PostSaleV6',
                ['saleJson' => json_encode($payload, JSON_THROW_ON_ERROR)],
                'post VAT-validated POS sale',
                120
            );
        }
        // Posting (with lot allocation) can exceed the default timeout under
        // load; BC keeps processing even if this connection drops, and the
        // caller verifies the posted invoice on connection errors.
        return $this->callSalesCodeunit(
            $usePosLocation ? 'PostSaleV5' : 'PostSaleV4',
            ['saleJson' => json_encode($payload, JSON_THROW_ON_ERROR)],
            'post POS sale',
            120
        );
    }

    public function verifyPostedSale(array $payload, bool $usePosLocation): array
    {
        $payload['usePosLocation'] = $usePosLocation;

        return $this->callSalesCodeunit(
            'VerifyPostedSale',
            ['saleJson' => json_encode($payload, JSON_THROW_ON_ERROR)],
            'verify the posted POS sale',
            120
        );
    }

    public function applyConfirmedMpesaPayment(array $payload): array
    {
        return $this->callSalesCodeunit(
            ! empty($payload['unappliedAmount']) ? 'ApplyConfirmedMpesaPaymentV3'
                : (! empty($payload['changeAmount']) ? 'ApplyConfirmedMpesaPaymentV2' : 'ApplyConfirmedMpesaPayment'),
            ['paymentJson' => json_encode($payload, JSON_THROW_ON_ERROR)],
            'apply confirmed M-Pesa payment to BC invoice',
            120
        );
    }

    public function posPaymentCapabilities(): array
    {
        return $this->callSalesCodeunit('GetPosPaymentCapabilities', [], 'check POS payment capabilities', 30);
    }

    public function applyPosPayment(array $payload): array
    {
        return $this->callSalesCodeunit(
            ! empty($payload['unappliedAmount']) ? 'ApplyPosPaymentV2' : 'ApplyPosPayment',
            ['paymentJson' => json_encode($payload, JSON_THROW_ON_ERROR)],
            'apply POS payment to BC invoice',
            120
        );
    }

    public function vatConfiguration(): array
    {
        return $this->callSalesCodeunit('GetVatConfiguration', [], 'read BC VAT Posting Setup', 120, [
            'items', 'customers', 'setups', 'currencies',
        ]);
    }

    public function pricingCapabilities(): array
    {
        return $this->callSalesCodeunit('GetPricingCapabilities', [], 'read BC pricing capabilities', 30);
    }

    public function promotionConfiguration(): array
    {
        return $this->callSalesCodeunit('GetPromotionConfiguration', [], 'read BC promotion setup', 120, [
            'bonusRules', 'giftRules',
        ]);
    }

    /**
     * Asks BC to authorize a reprint without rendering the report. The report
     * render registers the print and increments "No. Printed" exactly once.
     */
    public function authorizeSalesInvoiceReprint(string $invoiceId): array
    {
        return $this->callSalesCodeunit(
            'AuthorizePostedInvoiceReprint',
            ['invoiceId' => trim($invoiceId)],
            'authorize a posted sales invoice reprint'
        );
    }

    /**
     * Authorizes the reprint in BC before rendering a fresh PDF. Rendering the
     * report performs the standard print registration exactly once.
     */
    public function reprintSalesInvoiceReportPdf(string $invoiceId, ?int &$renderedReportId = null): string
    {
        $this->authorizeSalesInvoiceReprint($invoiceId);

        return $this->salesInvoiceReportPdf($invoiceId, $renderedReportId);
    }

    /**
     * Renders the posted sales invoice through the BC report-selection
     * pipeline (the Print action), returning the exact BC report PDF.
     */
    public function salesInvoiceReportPdf(string $invoiceId, ?int &$renderedReportId = null): string
    {
        $registeredReportId = (int) ($this->settings->business_central_invoice_report_id ?? 0);
        $unregisteredReportId = (int) ($this->settings->business_central_unregistered_invoice_report_id ?? 0);
        $renderedReportId = null;
        if ($unregisteredReportId > 0) {
            //BC picks the report from the customer's Registered flag.
            $result = $this->callSalesCodeunit(
                'GetPostedInvoicePdfV3',
                [
                    'invoiceId' => trim($invoiceId),
                    'registeredReportId' => (string) $registeredReportId,
                    'unregisteredReportId' => (string) $unregisteredReportId,
                ],
                'render posted sales invoice report PDF',
                self::PDF_TIMEOUT
            );
        } elseif ($registeredReportId > 0) {
            $renderedReportId = $registeredReportId;
            $result = $this->callSalesCodeunit(
                'GetPostedInvoicePdfV2',
                ['invoiceId' => trim($invoiceId), 'reportId' => (string) $registeredReportId],
                'render posted sales invoice report PDF',
                self::PDF_TIMEOUT
            );
        } else {
            $result = $this->callSalesCodeunit(
                'GetPostedInvoicePdf',
                ['invoiceId' => trim($invoiceId)],
                'render posted sales invoice report PDF',
                self::PDF_TIMEOUT
            );
        }

        if (array_key_exists('reportId', $result)) {
            $reportId = filter_var($result['reportId'], FILTER_VALIDATE_INT);
            if ($reportId === false || $reportId < 0
                || ($unregisteredReportId > 0 && ! in_array($reportId, [$registeredReportId, $unregisteredReportId], true))
                || ($unregisteredReportId === 0 && $registeredReportId > 0 && $reportId !== $registeredReportId)) {
                throw new RuntimeException('Business Central returned an invalid invoice report ID.');
            }
            $renderedReportId = $reportId;
        }

        $pdf = base64_decode((string) ($result['pdfBase64'] ?? ''), true);
        if ($pdf === false || $pdf === '' || ! str_starts_with($pdf, '%PDF')) {
            throw new RuntimeException('Business Central returned an invalid report PDF for this sales invoice.');
        }

        return $pdf;
    }

    protected function callSalesCodeunit(string $operation, array $parameters, string $operationLabel, int $timeout = 30, array $listFields = []): array
    {
        $url = trim((string) $this->settings->business_central_sales_codeunit_url);
        if ($url === '') {
            throw new RuntimeException('The Business Central POS sales codeunit URL is not configured.');
        }

        $serviceName = basename((string) parse_url($url, PHP_URL_PATH));
        if ($serviceName === '') {
            throw new RuntimeException('The Business Central POS sales codeunit URL has no service name.');
        }
        $namespace = 'urn:microsoft-dynamics-schemas/codeunit/'.$serviceName;
        $document = new \DOMDocument('1.0', 'UTF-8');
        $envelope = $document->createElementNS('http://schemas.xmlsoap.org/soap/envelope/', 'soap:Envelope');
        $body = $document->createElementNS('http://schemas.xmlsoap.org/soap/envelope/', 'soap:Body');
        $operationElement = $document->createElementNS($namespace, $operation);
        foreach ($parameters as $name => $value) {
            $parameterElement = $document->createElement($name);
            $parameterElement->appendChild($document->createTextNode((string) $value));
            $operationElement->appendChild($parameterElement);
        }
        $body->appendChild($operationElement);
        $envelope->appendChild($body);
        $document->appendChild($envelope);

        $response = $this->request($timeout)
            ->withHeaders(['SOAPAction' => $namespace.':'.$operation])
            ->withBody($document->saveXML(), 'text/xml; charset=utf-8')
            ->post($url);

        return $this->parseSoapResponse($response, $operationLabel, $listFields);
    }

    public function resourceUrl(string $resource): string
    {
        $base = rtrim((string) $this->settings->business_central_api_url, '/');
        $companyId = rawurlencode((string) $this->settings->business_central_company_id);

        return $base.'/companies('.$companyId.')/'.ltrim($resource, '/');
    }

    protected function request(int $timeout = 30): PendingRequest
    {
        $request = Http::acceptJson()->asJson()->timeout($timeout);
        $authType = $this->settings->business_central_auth_type ?: 'basic';

        if ($authType === 'basic') {
            return $request->withBasicAuth(
                (string) $this->settings->business_central_username,
                (string) $this->settings->business_central_secret
            );
        }

        return $request->withToken($authType === 'oauth2'
            ? $this->oauthToken()
            : (string) $this->settings->business_central_secret);
    }

    protected function oauthToken(): string
    {
        $cacheKey = 'business-central-token-'.sha1((string) $this->settings->business_central_client_id);

        return Cache::remember($cacheKey, now()->addMinutes(50), function () {
            $response = Http::asForm()->timeout(20)->post(
                (string) $this->settings->business_central_token_url,
                [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->settings->business_central_client_id,
                    'client_secret' => $this->settings->business_central_secret,
                    'scope' => $this->settings->business_central_scope,
                ]
            );
            $this->ensureSuccessful($response, 'authenticate');

            $token = $response->json('access_token');
            if (empty($token)) {
                throw new RuntimeException('Business Central authentication returned no access token.');
            }

            return $token;
        });
    }

    protected function ensureSuccessful($response, string $operation): void
    {
        if ($response->successful()) {
            return;
        }

        $result = $response->json();
        $message = is_array($result) ? $this->errorMessage($result) : null;
        if ($message === null) {
            $body = (string) $response->body();
            $message = str_contains(strtolower((string) $response->header('Content-Type')), 'text/html')
                ? trim(strip_tags($body)) : $body;
        }
        throw new BusinessCentralResponseException(
            $message, 'Business Central could not '.$operation.' (HTTP '.$response->status().')'
        );
    }

    protected function parseSoapResponse($response, string $operation, array $listFields = []): array
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $body = (string) $response->body();
        $loaded = $body !== '' && $document->loadXML($body, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            $this->ensureSuccessful($response, $operation);
            throw new RuntimeException('Business Central returned invalid SOAP XML while attempting to '.$operation.'.');
        }

        $xpath = new \DOMXPath($document);
        $fault = $xpath->query('//*[local-name()="Fault"]//*[local-name()="faultstring" or (local-name()="Text" and local-name(..)="Reason")]')->item(0);
        if (! $response->successful() || $fault) {
            $message = $fault?->textContent
                ?: $xpath->query('//*[local-name()="error"]/*[local-name()="message"]')->item(0)?->textContent
                ?: 'HTTP '.$response->status();
            throw new BusinessCentralResponseException($message, 'Business Central could not '.$operation);
        }

        $returnValue = $xpath->query('//*[local-name()="return_value"]')->item(0);
        if (! $returnValue) {
            throw new RuntimeException('Business Central returned no result while attempting to '.$operation.'.');
        }

        try {
            $result = json_decode($returnValue->textContent, true, 512, JSON_THROW_ON_ERROR);
            $envelope = $listFields ? json_decode($returnValue->textContent, false, 512, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException $e) {
            throw new RuntimeException('Business Central returned invalid result JSON while attempting to '.$operation.'.', 0, $e);
        }
        if (! is_array($result) || empty($result['success'])) {
            $message = is_array($result) ? $this->errorMessage($result) : null;
            if ($message !== null) {
                throw new BusinessCentralResponseException($message, 'Business Central could not '.$operation);
            }
            throw new RuntimeException('Business Central returned an unsuccessful result while attempting to '.$operation.'.');
        }
        foreach ($listFields as $field) {
            if (! is_object($envelope) || ! isset($envelope->{$field}) || ! is_array($envelope->{$field})) {
                throw new RuntimeException('Business Central returned an invalid '.$field.' collection while attempting to '.$operation.'.');
            }
        }

        return $result;
    }

    protected function errorMessage(array $result): ?string
    {
        $error = $result['error'] ?? null;
        $message = is_array($error) ? ($error['message'] ?? null) : $error;
        if ($message === null || $message === '') {
            $message = $result['message'] ?? null;
        }
        if (is_array($message)) {
            $message = $message['value'] ?? null;
        }

        return is_string($message) && trim($message) !== '' ? $message : null;
    }
}
