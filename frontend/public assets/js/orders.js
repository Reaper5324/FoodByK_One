document.addEventListener("DOMContentLoaded", () => {
    const list = document.getElementById("orderList");
    const feedback = document.getElementById("orderFeedback");
    const pageQuery = new URLSearchParams(window.location.search);
    const paymentState = pageQuery.get("payment");
    const returnedOrderId = pageQuery.get("order_id");
    let refreshTimer = null;
    let isRefreshing = false;
    let refreshInFlight = null;
    let refreshInterval = 30000;
    let unchangedPolls = 0;
    let renderedOrderFingerprint = null;
    let observedActiveOrderId = null;
    let observedOrderStatus = null;
    let lastTerminalOrderId = null;

    const money = (amount) => `R${Number(amount || 0).toFixed(2)}`;
    const element = (tag, className, value) => {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (value !== undefined) node.textContent = value;
        return node;
    };
    const dateText = (value) => {
        if (!value) return "To be confirmed";
        const date = new Date(String(value).replace(" ", "T"));
        return Number.isNaN(date.getTime()) ? value : date.toLocaleString([], { dateStyle: "medium", timeStyle: "short" });
    };
    const setFeedback = (text, visible = true) => {
        feedback.textContent = text;
        feedback.hidden = !visible;
        if (visible && text && !text.startsWith("Order updates refresh")) {
            window.foodByKNotify?.(text, /unable|could not|problem|error|failed/i.test(text) ? "error" : "info");
        }
    };
    const showOrderSkeleton = () => {
        list.setAttribute("aria-busy", "true");
        const card = element("article", "skeleton skeleton-card");
        card.setAttribute("aria-hidden", "true");
        list.replaceChildren(card);
    };

    function showNoCurrentOrder() {
        renderedOrderFingerprint = null;
        list.replaceChildren();
        list.setAttribute("aria-busy", "false");
        let firstName = "there";
        try {
            const user = JSON.parse(localStorage.getItem("foodByKUser") || "null");
            firstName = user?.full_name?.trim()?.split(/\s+/)[0] || firstName;
        } catch (error) {
            // Keep the generic greeting when no usable local profile is stored.
        }
        const empty = element("article", "current-order-empty");
        empty.append(
            element("p", "current-order-kicker", "A little room for something delicious"),
            element("h3", "", `Hi ${firstName}, you have no current orders.`),
            element("p", "", "When you place an order, you can follow its progress here."));
        const browse = element("a", "btn btn-primary", "Browse the menu");
        browse.href = "menu.html";
        empty.appendChild(browse);
        list.appendChild(empty);
        if (paymentState === "pending") {
            setFeedback("PayFast is confirming your card setup. Orders appear here after confirmation; incomplete setups expire automatically after 30 minutes.");
        } else if (paymentState === "cancelled") {
            setFeedback("Card setup was cancelled. No order was sent to the staff team.");
        } else {
            setFeedback("", false);
        }
    }

    function renderOrder(bundle) {
        const order = bundle.order || {};
        const items = bundle.items || [];
        const isDelivery = order.fulfilment_type === "delivery";
        const card = element("article", "order-card");
        const top = element("header", "order-card-header");
        const heading = document.createElement("div");
        heading.append(element("h3", "", `Order #${order.id}`), element("p", "order-number", `Placed ${dateText(order.created_at)}`));
        const statusLabel = order.status === "ready"
            ? (isDelivery ? "out for delivery" : "ready for collection")
            : (order.status === "completed"
                ? (isDelivery ? "delivered" : "collected")
                : (order.status || "submitted").replaceAll("_", " "));
        top.append(heading, element("span", "order-status-label", statusLabel));
        card.appendChild(top);
        const reportLink = document.getElementById("orderSupportLink");
        if (reportLink) {
            const link = document.createElement("a");
            link.href = `support.html?category=order&order_id=${encodeURIComponent(order.id)}&context=${encodeURIComponent(`order #${order.id}`)}`;
            link.textContent = `Report an issue with order #${order.id}`;
            reportLink.replaceChildren(link);
            reportLink.hidden = false;
        }

        const content = element("div", "order-card-content");
        const main = element("div", "order-card-main");
        const side = element("aside", "order-card-side");

        if (order.status === "submitted") {
            main.appendChild(element("p", "order-status-message", "Your order is with our team for review. We’ll update this page as it moves through the kitchen."));
        }
        if (order.status === "declined" && order.decline_reason) main.appendChild(element("p", "order-reason", `This order was declined: ${order.decline_reason}`));
        if (order.status === "cancelled") main.appendChild(element("p", "order-reason", "This order has been cancelled."));
        if (order.cancel_reason === "Customer cancellation refund pending") {
            main.appendChild(element("p", "order-status-message", "Your cancellation and PayFast refund request are being processed. Please do not submit another cancellation request."));
        }
        if (order.status === "payment_failed") main.appendChild(element("p", "order-reason", "We couldn’t confirm payment for this order. Please contact Food by K for help."));

        const progress = isDelivery
            ? [
                { status: "submitted", label: "Received" },
                { status: "accepted", label: "Confirmed" },
                { status: "paid", label: "Paid" },
                { status: "preparing", label: "Preparing" },
                { status: "ready", label: "Out for delivery" },
                { status: "completed", label: "Delivered" }
            ]
            : [
                { status: "submitted", label: "Received" },
                { status: "accepted", label: "Confirmed" },
                { status: "paid", label: "Paid" },
                { status: "preparing", label: "Preparing" },
                { status: "ready", label: "Ready for collection" },
                { status: "completed", label: "Collected" }
            ];
        const progressTrack = element("div", `order-progress${isDelivery ? " order-progress-delivery" : " order-progress-collection"}`);
        progressTrack.setAttribute("aria-label", `${isDelivery ? "Delivery" : "Collection"} progress`);
        const current = ["adjusted", "charge_pending", "payment_failed"].includes(order.status) ? "accepted" : order.status;
        const currentIndex = progress.findIndex(({ status }) => status === current);
        progress.forEach(({ status, label }, index) => {
            const step = element("div", `order-step${index < currentIndex ? " is-done" : ""}${index === currentIndex ? " is-current" : ""}`, label);
            if (index === currentIndex) step.setAttribute("aria-current", "step");
            progressTrack.appendChild(step);
        });
        if (["declined", "cancelled"].includes(order.status)) progressTrack.hidden = true;
        main.appendChild(element("h4", "", "Order progress"));
        main.appendChild(progressTrack);

        main.appendChild(element("h4", "", "Order items"));
        const itemList = element("div", "order-items");
        items.forEach((item) => {
            const row = element("div", "order-item");
            const image = document.createElement("img");
            image.className = "order-item-image";
            image.src = item.image_url || "../../images/menu/BoxFresh.jpeg";
            image.alt = item.product_name || "Food by K menu item";
            image.loading = "lazy";
            image.addEventListener("error", () => { image.hidden = true; }, { once: true });
            const freeQuantity = Math.max(0, Number(item.free_quantity || 0));
            const itemLabel = `${item.quantity} × ${item.product_name || "Food by K item"}${freeQuantity ? ` (${freeQuantity} free)` : ""}`;
            const name = element("span", "order-item-name", itemLabel);
            const description = element("div", "order-item-description");
            description.append(image, name);
            if (Array.isArray(item.customizations) && item.customizations.length) {
                name.appendChild(element("small", "order-item-customizations", `Extras: ${item.customizations.map((option) => option.name).join(", ")}`));
            }
            row.append(description, element("strong", "", money(Number(item.quantity) * Number(item.unit_price))));
            itemList.appendChild(row);
        });
        main.appendChild(itemList);

        side.appendChild(element("h4", "", "Order total"));
        const rewardsUsed = Math.max(0, Number(order.loyalty_points_redeemed || 0) - Number(order.loyalty_points_refunded || 0));
        const promotionCode = bundle.promotion?.code || order.promotion_code;
        const promotionTargets = bundle.promotion?.target_product_names || [];
        const promotionLabel = promotionCode
            ? `Promotion ${promotionCode}${promotionTargets.length ? ` · ${promotionTargets.join(", ")}` : ""}`
            : "Promotion discount";
        const basketMode = order.pricing_mode === "basket_cost_recovery";
        const priceRows = basketMode
            ? [["Items after discounts", order.subtotal], ...(Number(order.service_fee_amount || 0) > 0
                ? [["Service fee", Number(order.service_fee_amount)]]
                : [])]
            : [["Subtotal", order.subtotal], [promotionLabel, -Number(order.locked_discount || 0)]];
        if (!basketMode && rewardsUsed > 0) priceRows.push([`Loyalty points (${rewardsUsed.toFixed(2)})`, -rewardsUsed]);
        priceRows.push(["Delivery fee", order.delivery_fee]);
        priceRows.forEach(([label, amount]) => {
            const row = element("div", "order-summary-row");
            row.append(element("span", "", label), element("span", "", `${Number(amount) < 0 ? "−" : ""}${money(Math.abs(Number(amount || 0)))}`));
            side.appendChild(row);
        });
        const total = element("div", "order-summary-row order-summary-total");
        const orderTotal = basketMode
            ? Number(order.subtotal || 0) + Number(order.service_fee_amount || 0) + Number(order.delivery_fee || 0)
            : Number(order.subtotal || 0) + Number(order.delivery_fee || 0) - Number(order.locked_discount || 0) - rewardsUsed;
        total.append(element("strong", "", "Total"), element("strong", "", money(Math.max(0, orderTotal))));
        side.appendChild(total);
        if (basketMode) {
            side.appendChild(element("p", "order-muted", "Menu prices include an order-cost component. Any remaining service fee is listed separately."));
        }
        const meta = element("div", "order-meta");
        const fulfilment = element("div");
        fulfilment.append(element("strong", "", order.fulfilment_type === "delivery" ? "Delivery" : "Collection"), element("span", "", order.fulfilment_type === "delivery" ? (bundle.address?.raw_address || "Delivery address on file") : "Collect from Food by K"));
        const time = element("div");
        time.append(element("strong", "", order.confirmed_window_start ? "Confirmed time" : "Requested time"), element("span", "", dateText(order.confirmed_window_start || order.requested_window_start)));
        meta.append(fulfilment, time);
        side.appendChild(meta);

        if (order.status === "submitted" && paymentState === "pending") {
            side.appendChild(element("p", "order-muted", "Secure card setup is returning to us. Your card is not charged while the team reviews your order."));
        }
        if (["submitted", "accepted", "adjusted", "payment_failed", "paid", "preparing"].includes(order.status)
            && order.cancel_reason !== "Customer cancellation refund pending") {
            const actions = element("div", "order-actions");
            const details = document.createElement("details");
            const summary = element("summary", "", "Request cancellation");
            details.appendChild(summary);
            const cancelForm = document.createElement("form");
            cancelForm.className = "order-cancel-form";
            const reasonLabel = document.createElement("label");
            reasonLabel.textContent = "Reason for cancellation";
            const reasonInput = document.createElement("input");
            reasonInput.name = "reason";
            reasonInput.required = true;
            reasonInput.maxLength = 255;
            reasonInput.value = "Customer request";
            reasonLabel.appendChild(reasonInput);
            cancelForm.appendChild(reasonLabel);
            if (["paid", "preparing"].includes(order.status)) {
                const bankFieldset = document.createElement("fieldset");
                bankFieldset.className = "order-cancel-bank-details";
                const legend = document.createElement("legend");
                legend.textContent = "Bank payout details, if PayFast requests them";
                bankFieldset.appendChild(legend);
                const addBankField = (name, label, maxLength = 255) => {
                    const fieldLabel = document.createElement("label");
                    fieldLabel.textContent = label;
                    const input = document.createElement("input");
                    input.name = name;
                    input.maxLength = maxLength;
                    fieldLabel.appendChild(input);
                    bankFieldset.appendChild(fieldLabel);
                };
                addBankField("bank_account_holder", "Account holder");
                addBankField("bank_name", "Bank name (as listed by PayFast)");
                addBankField("bank_branch_code", "Branch code", 6);
                addBankField("bank_account_number", "Account number", 12);
                const typeLabel = document.createElement("label");
                typeLabel.textContent = "Account type";
                const typeSelect = document.createElement("select");
                typeSelect.name = "bank_account_type";
                typeSelect.append(new Option("Select account type", ""), new Option("Current", "current"), new Option("Savings", "savings"));
                typeLabel.appendChild(typeSelect);
                bankFieldset.appendChild(typeLabel);
                bankFieldset.appendChild(element("small", "order-muted", "PayFast receives these details only if its refund API requires a bank payout. Food by K does not save them."));
                cancelForm.appendChild(bankFieldset);
                cancelForm.appendChild(element("p", "order-muted", "Online cancellation and automatic PayFast refunds are available when PayFast is in production mode. If it is still in sandbox, no refund can be sent."));
            }
            const cancelButton = element("button", "btn order-cancel", "Submit cancellation request");
            cancelButton.type = "submit";
            cancelForm.appendChild(cancelButton);
            cancelForm.addEventListener("submit", async (event) => {
                event.preventDefault();
                cancelButton.disabled = true;
                cancelButton.textContent = "Processing…";
                const payload = { reason: reasonInput.value.trim() };
                if (["paid", "preparing"].includes(order.status)) {
                    payload.bank_details = Object.fromEntries(new FormData(cancelForm).entries());
                    delete payload.bank_details.reason;
                }
                const result = await apiPost(`/orders/${order.id}/cancel`, payload);
                cancelButton.disabled = false;
                cancelButton.textContent = "Submit cancellation request";
                if (!result?.success) {
                    setFeedback(result?.error || "Unable to cancel this order. Please try again.");
                    return;
                }
                const refundStatus = result.data?.refund_status;
                setFeedback(refundStatus === "pending"
                    ? "Your cancellation is recorded. PayFast is still confirming the refund; the Food by K team has been notified."
                    : refundStatus === "submitted"
                        ? "Your cancellation was recorded and PayFast accepted the refund request. Settlement may take time."
                        : "Your order has been cancelled.");
                await loadOrders(true);
            });
            details.appendChild(cancelForm);
            actions.appendChild(details);
            side.appendChild(actions);
        }
        content.append(main, side);
        card.appendChild(content);
        return card;
    }

    async function loadOrders(forceRender = false) {
        if (isRefreshing) return refreshInFlight;
        isRefreshing = true;
        if (!list.childElementCount) showOrderSkeleton();
        refreshInFlight = (async () => {
        const previousFingerprint = renderedOrderFingerprint;
        const result = await apiGet("/orders?limit=1");
        if (!result.success) {
            if (list.querySelector(".skeleton")) list.replaceChildren();
            list.setAttribute("aria-busy", "false");
            setFeedback(result.error || "Unable to load your orders.");
            if (result.status === 401) {
                const login = element("a", "btn btn-primary", "Log in to view your orders");
                login.href = "../auth/login.html";
                feedback.appendChild(document.createTextNode(" "));
                feedback.appendChild(login);
            }
            return false;
        }
        const newestOrder = result.data?.orders?.[0] || null;
        if (!newestOrder) {
            observedActiveOrderId = null;
            lastTerminalOrderId = null;
            showNoCurrentOrder();
            return true;
        }
        if (String(lastTerminalOrderId) === String(newestOrder.id)
            && ["completed", "declined", "cancelled"].includes(newestOrder.status)) {
            // Keep a lightweight list check so an order placed in another tab can
            // still appear, but do not reload terminal order details every minute.
            showNoCurrentOrder();
            refreshInterval = 60000;
            return true;
        }
        if (String(lastTerminalOrderId) !== String(newestOrder.id)) lastTerminalOrderId = null;
        setFeedback("Order updates refresh automatically while this page is open.", false);
        const detail = await apiGet(`/orders/${newestOrder.id}`);
        if (!detail.success) {
            if (list.querySelector(".skeleton")) list.replaceChildren();
            list.setAttribute("aria-busy", "false");
            setFeedback(detail.error || "Unable to load your newest order.");
            return false;
        }

        const { order, items, address } = detail.data;
        if (String(observedActiveOrderId) === String(order.id) && observedOrderStatus && observedOrderStatus !== order.status) {
            const statusMessage = {
                accepted: `Order #${order.id} was confirmed by our team.`,
                paid: `Payment for order #${order.id} was received.`,
                payment_failed: `We could not confirm payment for order #${order.id}. Please contact Food by K.`,
                preparing: `The kitchen is preparing order #${order.id}.`,
                ready: order.fulfilment_type === "delivery" ? `Order #${order.id} is out for delivery.` : `Order #${order.id} is ready for collection.`,
                completed: `Order #${order.id} is complete.`,
                declined: `Order #${order.id} could not be accepted.`
            }[order.status];
            if (statusMessage) window.foodByKNotify?.(statusMessage, ["declined", "payment_failed"].includes(order.status) ? "error" : "success");
        }
        if (["completed", "declined", "cancelled"].includes(order?.status)) {
            const completedOrderWasBeingTracked = String(observedActiveOrderId) === String(order.id)
                || String(returnedOrderId) === String(order.id);
            const alreadyThanked = sessionStorage.getItem("foodByKThankedOrder") === String(order.id);
            if (order.status === "completed" && completedOrderWasBeingTracked && !alreadyThanked) {
                sessionStorage.setItem("foodByKCompletedOrder", String(order.id));
                window.location.replace(`menu.html?order_complete=1&order_id=${encodeURIComponent(order.id)}`);
                return false;
            }
            lastTerminalOrderId = order.id;
            observedActiveOrderId = null;
            showNoCurrentOrder();
            refreshInterval = 60000;
            return true;
        }
        observedActiveOrderId = order?.id ?? newestOrder.id;
        observedOrderStatus = order?.status ?? newestOrder.status;

        const fingerprint = JSON.stringify({
            order: order && {
                id: order.id,
                status: order.status,
                updated_at: order.updated_at,
                created_at: order.created_at,
                decline_reason: order.decline_reason,
                fulfilment_type: order.fulfilment_type,
                subtotal: order.subtotal,
                locked_discount: order.locked_discount,
                delivery_fee: order.delivery_fee,
                confirmed_window_start: order.confirmed_window_start,
                requested_window_start: order.requested_window_start
            },
            items: (items || []).map(({ product_name, quantity, unit_price, customizations }) => ({ product_name, quantity, unit_price, customizations })),
            address: address?.raw_address || null
        });
        if (!forceRender && fingerprint === renderedOrderFingerprint) {
            unchangedPolls += 1;
            refreshInterval = unchangedPolls >= 3 ? 60000 : 30000;
            return true;
        }

        const scrollPosition = window.scrollY;
        renderedOrderFingerprint = fingerprint;
        unchangedPolls = 0;
        refreshInterval = 30000;
        list.replaceChildren(renderOrder(detail.data));
        list.setAttribute("aria-busy", "false");
        window.requestAnimationFrame(() => window.scrollTo(0, scrollPosition));
        return previousFingerprint !== fingerprint;
        })();
        try { return await refreshInFlight; }
        finally { isRefreshing = false; refreshInFlight = null; }
    }

    loadOrders().then(async () => {
        if (paymentState === "pending" && returnedOrderId) {
            setFeedback("PayFast returned you to Food by K. Waiting for the secure card setup confirmation…");
            for (let attempt = 0; attempt < 20; attempt += 1) {
                const confirmation = await apiGet(`/orders/${encodeURIComponent(returnedOrderId)}`);
                if (confirmation?.success && confirmation.data?.payment?.gateway_token) {
                    await loadOrders(true);
                    setFeedback("Your card setup is confirmed. Your order is now with the Food by K team.");
                    break;
                }
                if (confirmation?.success && confirmation.data?.order?.status === "cancelled") {
                    setFeedback("Card setup was not completed, so this order was cancelled. No order was sent to the staff team.");
                    break;
                }
                await new Promise((resolve) => window.setTimeout(resolve, 2000));
            }
        }
        const scheduleRefresh = (delay = refreshInterval) => {
            window.clearTimeout(refreshTimer);
            if (document.visibilityState !== "visible") return;
            refreshTimer = window.setTimeout(async () => {
                await loadOrders();
                scheduleRefresh();
            }, delay);
        };
        document.addEventListener("visibilitychange", () => {
            window.clearTimeout(refreshTimer);
            if (document.visibilityState === "visible") {
                loadOrders().finally(() => scheduleRefresh());
            }
        });
        scheduleRefresh();
    });
    window.addEventListener("pagehide", () => window.clearTimeout(refreshTimer), { once: true });
});
