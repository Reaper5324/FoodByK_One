<?php

class CommissionController extends Controller {

    public function configuration(Request $request): Response {
        return $this->respond((new CommissionService())->adminConfiguration());
    }

    public function history(Request $request): Response {
        return $this->respond((new CommissionService())->adminHistory());
    }

    public function financials(Request $request): Response {
        return $this->respond((new CommissionService())->adminFinancials());
    }

    public function updateConfiguration(Request $request): Response {
        return $this->respond((new CommissionService())->updateConfiguration(
            $request->body,
            (int) ($request->attributes['user']->id ?? 0)
        ));
    }
}
