<?php

class PromotionController extends Controller {

    public function active(Request $request): Response {
        return $this->respond((new PromotionService())->listActive());
    }

    public function validateCart(Request $request): Response {
        $code = $request->input('code', '');
        if (!is_string($code) || trim($code) === '') return Response::error('Enter a promotion code.', 422);
        return $this->respond((new PromotionService())->validateForCart((int) $request->user()->id, $code));
    }
}
