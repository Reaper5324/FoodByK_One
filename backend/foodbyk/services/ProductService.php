<?php

class ProductService {
    private const MAX_NAME_LENGTH = 150;
    private const MAX_DESCRIPTION_LENGTH = 2000;
    private const MAX_IMAGE_BYTES = 2097152; // matches PHP's default upload_max_filesize
    private const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    private ?object $imageStorageClient = null;

    public function listAvailable(): array {
        $products = $this->withOptions($this->withImageUrls(array_values(array_filter(
            Product::findAvailable(),
            fn(Product $product) => $this->isPubliclyAvailable($product)
        ))), false);
        return $this->success($this->publicProductArrays($products));
    }

    public function listForAdmin(): array {
        $products = array_values(array_filter(
            Product::findAll(),
            fn(Product $product) => $product->status !== Product::STATUS_REMOVED
        ));
        foreach ($products as $product) {
            $product->image_key = $product->image_url;
        }
        $products = $this->withOptions($this->withImageUrls($products), true);
        return $this->success($this->adminProductArrays($products));
    }

    public function listForStaff(): array {
        $products = array_values(array_filter(
            Product::findAll(),
            fn(Product $product) => $product->status !== Product::STATUS_REMOVED
        ));
        return $this->success($this->publicProductArrays(
            $this->withOptions($this->withImageUrls($products), false)
        ));
    }

    public function listByCategory(int $categoryId, ?string $search = null): array {
        if ($categoryId <= 0) {
            return $this->failure('Invalid category.');
        }

        $products = $this->withOptions($this->withImageUrls(array_values(array_filter(
            Product::findByCategory($categoryId, $search),
            fn(Product $product) => $this->isPubliclyAvailable($product)
        ))), false);
        return $this->success($this->publicProductArrays($products));
    }

    public function findAvailableById(int $productId): array {
        if ($productId <= 0) {
            return $this->failure('Invalid product.');
        }

        $product = Product::findById($productId);
        if ($product === null || !$this->isPubliclyAvailable($product)) {
            return $this->failure('Product not found.');
        }
        $product = $this->withOptions([$this->withImageUrl($product)], false)[0];
        return $this->success($this->publicProductArrays([$product])[0]);
    }

    public function search(string $query): array {
        $query = trim($query);
        if ($query === '' || $this->stringLength($query) > 100) {
            return $this->failure('Enter a search term between 1 and 100 characters.');
        }

        $products = $this->withOptions($this->withImageUrls(array_values(array_filter(
            Product::search($query),
            fn(Product $product) => $this->isPubliclyAvailable($product)
        ))), false);
        return $this->success($this->publicProductArrays($products));
    }

    public function uploadImage(array $file): array {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return $this->failure('Image is too large. Use a file under 2 MB.');
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
            return $this->failure('Choose an image to upload.');
        }
        if (($file['size'] ?? 0) > self::MAX_IMAGE_BYTES) {
            return $this->failure('Image is too large. Use a file under 2 MB.');
        }
        if (AWS_S3_BUCKET_NAME === '' || AWS_ACCESS_KEY_ID === '' || AWS_SECRET_ACCESS_KEY === '') {
            return $this->failure('Image storage is not configured.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $extension = self::IMAGE_TYPES[$mime] ?? null;
        if ($extension === null) {
            return $this->failure('Image must be a JPEG, PNG or WebP file.');
        }

        $key = 'menu/' . bin2hex(random_bytes(16)) . '.' . $extension;
        try {
            $this->storageClient()->putObject([
                'Bucket' => AWS_S3_BUCKET_NAME,
                'Key' => $key,
                'Body' => file_get_contents($file['tmp_name']),
                'ContentType' => $mime,
            ]);
        } catch (Throwable $error) {
            error_log('Unable to upload menu image: ' . $error->getMessage());
            return $this->failure('Unable to upload product image.');
        }

        return $this->success(['key' => $key]);
    }

    public function create(array $input): array {
        $validated = $this->validateProductInput($input);
        if (!$validated['success']) {
            return $validated;
        }

        $data = $validated['data'];
        if (Category::findById($data['category_id']) === null) {
            return $this->failure('Category not found.');
        }

        $optionList = array_key_exists('options', $input) ? (new ProductOptionService())->validateList($input['options']) : $this->success([]);
        if (!$optionList['success']) return $optionList;

        $product = new Product(...$data);
        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            if (!$product->save()) throw new RuntimeException('Unable to create product.');
            $savedOptions = (new ProductOptionService())->replaceForProduct((int) $product->id, $optionList['data']);
            if (!$savedOptions['success']) throw new RuntimeException($savedOptions['error']);
            $product->options = $savedOptions['data'];
            $db->commit();
            return $this->success($this->adminProductArrays([$this->withImageUrl($product)])[0]);
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Unable to create product and customizations: ' . $error->getMessage());
            return $this->failure('Unable to create product. Please try again.');
        }
    }

    public function update(int $productId, array $input): array {
        $product = Product::findById($productId);
        if ($product === null || $product->status === Product::STATUS_REMOVED) {
            return $this->failure('Product not found.');
        }

        $validated = $this->validateProductInput($input, $product);
        if (!$validated['success']) {
            return $validated;
        }

        $data = $validated['data'];
        if ($data['category_id'] !== $product->category_id && Category::findById($data['category_id']) === null) {
            return $this->failure('Category not found.');
        }
        $optionList = array_key_exists('options', $input) ? (new ProductOptionService())->validateList($input['options']) : null;
        if ($optionList !== null && !$optionList['success']) return $optionList;
        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            foreach ($data as $field => $value) $product->$field = $value;
            if (!$product->save()) throw new RuntimeException('Unable to update product.');
            if ($optionList !== null) {
                $savedOptions = (new ProductOptionService())->replaceForProduct($productId, $optionList['data']);
                if (!$savedOptions['success']) throw new RuntimeException($savedOptions['error']);
                $product->options = $savedOptions['data'];
            } else {
                $product->options = (new ProductOptionService())->listForProducts([$productId], true)[$productId] ?? [];
            }
            $db->commit();
            return $this->success($this->adminProductArrays([$this->withImageUrl($product)])[0]);
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Unable to update product and customizations: ' . $error->getMessage());
            return $this->failure('Unable to update product. Please try again.');
        }
    }

    public function setAvailability(int $productId, bool $available): array {
        $product = Product::findById($productId);
        if ($product === null || $product->status === Product::STATUS_REMOVED) {
            return $this->failure('Product not found.');
        }

        $product->is_available = $available;
        if (!$product->save()) return $this->failure('Unable to update product availability.');
        return $this->success($this->publicProductArrays([$this->withImageUrl($product)])[0]);
    }

    public function remove(int $productId): array {
        $product = Product::findById($productId);
        if ($product === null) {
            return $this->failure('Product not found.');
        }

        $product->status = Product::STATUS_REMOVED;
        $product->is_available = false;
        if (!$product->save()) return $this->failure('Unable to remove product.');
        return $this->success($this->adminProductArrays([$this->withImageUrl($product)])[0]);
    }

    public function validateProductInput(array $input, ?Product $existing = null): array {
        $categoryId = $input['category_id'] ?? $existing?->category_id;
        $name = trim((string) ($input['name'] ?? $existing?->name ?? ''));
        $descriptionInput = array_key_exists('description', $input)
            ? $input['description']
            : ($existing?->description ?? '');
        if (array_key_exists('selling_price', $input)) {
            return $this->failure('Selling price is calculated by the server; send base_price instead.');
        }
        if (array_key_exists('base_price', $input) && array_key_exists('price', $input)) {
            $basePriceCents = CommissionService::moneyToCents($input['base_price']);
            $legacyPriceCents = CommissionService::moneyToCents($input['price']);
            if ($basePriceCents === null || $legacyPriceCents === null || $basePriceCents !== $legacyPriceCents) {
                return $this->failure('Send either base_price or the legacy price field, not conflicting values.');
            }
        }
        $price = $input['base_price'] ?? $input['price'] ?? $existing?->price;
        $imageUrl = $input['image_url'] ?? $existing?->image_url;
        $isAvailable = $input['is_available'] ?? $existing?->is_available ?? true;
        $status = $input['status'] ?? $existing?->status ?? Product::STATUS_ACTIVE;

        if ($descriptionInput !== null && !is_string($descriptionInput)) {
            return $this->failure('Product description must be text.');
        }
        $description = trim($descriptionInput ?? '');
        if (filter_var($categoryId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            return $this->failure('Invalid category.');
        }
        if ($name === '' || $this->stringLength($name) > self::MAX_NAME_LENGTH) {
            return $this->failure('Product name must be between 1 and 150 characters.');
        }
        if ($this->stringLength($description) > self::MAX_DESCRIPTION_LENGTH) {
            return $this->failure('Product description cannot exceed 2000 characters.');
        }
        $validatedPrice = InputValidator::nonNegativeMoney($price);
        if ($validatedPrice === null) {
            return $this->failure('Invalid product price.');
        }
        if ($imageUrl !== null && $imageUrl !== '' && filter_var($imageUrl, FILTER_VALIDATE_URL) === false
            && !$this->isValidBucketKey((string) $imageUrl)) {
            return $this->failure('Invalid product image URL.');
        }
        if (!is_bool($isAvailable) && !in_array($isAvailable, [0, 1, '0', '1'], true)) {
            return $this->failure('Invalid product availability.');
        }
        if (!in_array($status, [Product::STATUS_ACTIVE, Product::STATUS_INACTIVE], true)) {
            return $this->failure('Invalid product status.');
        }

        return $this->success([
            'category_id' => (int) $categoryId,
            'name' => $name,
            'description' => $description,
            'price' => $validatedPrice,
            'is_available' => (bool) $isAvailable,
            'status' => $status,
            'image_url' => $imageUrl === '' ? null : $imageUrl,
        ]);
    }

    private function isPubliclyAvailable(Product $product): bool {
        return $product->status === Product::STATUS_ACTIVE && $product->is_available;
    }

    private function withImageUrls(array $products): array {
        foreach ($products as $product) {
            if ($product instanceof Product) {
                $this->withImageUrl($product);
            }
        }
        return $products;
    }

    private function withOptions(array $products, bool $includeUnavailable): array {
        $options = (new ProductOptionService())->listForProducts(
            array_map(static fn(Product $product): int => $product->id,
                array_values(array_filter($products, static fn($product): bool => $product instanceof Product))),
            $includeUnavailable
        );
        foreach ($products as $product) {
            if ($product instanceof Product) $product->options = $options[$product->id] ?? [];
        }
        return $products;
    }

    private function publicProductArrays(array $products): array {
        $commissionService = new CommissionService();
        $configuration = $commissionService->currentConfiguration();
        return array_map(function (Product $product) use ($commissionService, $configuration): array {
            $basePriceCents = CommissionService::moneyToCents($product->price);
            if ($basePriceCents === null) throw new RuntimeException('Stored product price is invalid.');
            return [
                'id' => $product->id,
                'category_id' => $product->category_id,
                'name' => $product->name,
                'description' => $product->description,
                'price' => $commissionService->sellingPriceCents($basePriceCents, $configuration) / 100,
                'price_basis' => $configuration->status === 'active'
                    && $configuration->pricing_mode === BasketPricingService::MODE_BASKET_COST_RECOVERY
                        ? 'basket_starting_price'
                        : 'item_price',
                'is_available' => $product->is_available,
                'status' => $product->status,
                'image_url' => $product->image_url,
                'options' => $product->options,
                'created_at' => $product->created_at,
                'updated_at' => $product->updated_at,
            ];
        }, $products);
    }

    private function adminProductArrays(array $products): array {
        $commissionService = new CommissionService();
        $configuration = $commissionService->currentConfiguration();
        return array_map(static function (Product $product) use ($commissionService, $configuration): array {
            $basePriceCents = CommissionService::moneyToCents($product->price);
            if ($basePriceCents === null) throw new RuntimeException('Stored product price is invalid.');
            return [
                'id' => $product->id,
                'category_id' => $product->category_id,
                'name' => $product->name,
                'description' => $product->description,
                'base_price' => $basePriceCents / 100,
                'selling_price' => $configuration->pricing_mode === BasketPricingService::MODE_BASKET_COST_RECOVERY
                    ? null
                    : $commissionService->sellingPriceCents($basePriceCents, $configuration) / 100,
                'proposed_selling_price' => $configuration->pricing_mode === BasketPricingService::MODE_BASKET_COST_RECOVERY
                    ? null
                    : CommissionService::calculateSellingPriceCents($basePriceCents, $configuration->commission_rate_bps) / 100,
                'commission_status' => $configuration->status,
                'pricing_mode' => $configuration->pricing_mode,
                'price' => $basePriceCents / 100,
                'is_available' => $product->is_available,
                'status' => $product->status,
                'image_url' => $product->image_url,
                'image_key' => $product->image_key ?? $product->image_url,
                'options' => $product->options,
                'created_at' => $product->created_at,
                'updated_at' => $product->updated_at,
            ];
        }, $products);
    }

    public function imageUrlForOrderItem(Product $product): ?string {
        return $this->withImageUrl($product)->image_url;
    }

    private function withImageUrl(Product $product): Product {
        $key = trim((string) $product->image_url);
        if ($key === '' || filter_var($key, FILTER_VALIDATE_URL) !== false) {
            return $product;
        }

        // Restrict image keys to the expected bucket path.
        if (!$this->isValidBucketKey($key)) {
            $product->image_url = null;
            return $product;
        }

        if (AWS_S3_BUCKET_NAME === '' || AWS_ACCESS_KEY_ID === '' || AWS_SECRET_ACCESS_KEY === '') {
            $product->image_url = null;
            return $product;
        }

        try {
            $command = $this->storageClient()->getCommand('GetObject', [
                'Bucket' => AWS_S3_BUCKET_NAME,
                'Key' => $key,
            ]);
            $request = $this->storageClient()->createPresignedRequest($command, '+1 hour');
            $product->image_url = (string) $request->getUri();
        } catch (Throwable $error) {
            error_log('Unable to create a signed menu image URL.');
            $product->image_url = null;
        }

        return $product;
    }

    private function storageClient(): object {
    $config = [
        'version'    => 'latest',
        'region'     => AWS_DEFAULT_REGION,
        'use_path_style_endpoint' => false,
        'credentials' => [
            'key'    => AWS_ACCESS_KEY_ID,
            'secret' => AWS_SECRET_ACCESS_KEY,
        ],
    ];

    // Only set endpoint if explicitly provided (not needed for native AWS S3)
    if (AWS_ENDPOINT_URL !== '') {
        $config['endpoint'] = AWS_ENDPOINT_URL;
    }

    return $this->imageStorageClient ??= new \Aws\S3\S3Client($config);
}


    private function isValidBucketKey(string $key): bool {
        return !str_starts_with($key, '/') && !str_contains($key, '..')
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,254}$/', $key) === 1;
    }

    private function stringLength(string $value): int {
        return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
    }

    private function success(mixed $data): array {
        return ['success' => true, 'data' => $data, 'error' => null];
    }

    private function failure(string $error): array {
        return ['success' => false, 'data' => null, 'error' => $error];
    }
}
