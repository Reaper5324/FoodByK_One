const ADMIN_ONLY_PAGES = new Set([
    "categories.html",
    "promotions.html",
    "customers.html",
    "support-tickets.html",
    "staff-users.html",
    "reports.html",
    "settings.html"
]);

const STAFF_ALLOWED_PAGES = new Set([
    "orders.html",
    "menu-items.html"
]);




const uploadProductImage = async (file) => {
    const csrfToken = await ensureCsrfToken();
    const formData = new FormData();
    formData.append("image", file);
    try {
        const response = await fetch(API_BASE_URL + "/admin/products/image", {
            method: "POST",
            body: formData,
            credentials: "include",
            headers: { ...buildSessionHeaders(), ...(csrfToken ? { "X-CSRF-Token": csrfToken } : {}) }
        });
        const result = await response.json().catch(() => null);
        if (!response.ok || !result?.success) {
            return { success: false, data: null, error: result?.error || "The image could not be uploaded." };
        }
        return { success: true, data: result.data, error: null };
    } catch {
        return { success: false, data: null, error: "The image could not be uploaded. Check your connection and try again." };
    }
};

const createProductOptionRow = (option = {}) => {
    const row = document.createElement("div");
    row.className = "optional-extra-row";

    const name = document.createElement("input");
    name.type = "text";
    name.className = "item-option-name";
    name.maxLength = 100;
    name.placeholder = "e.g. Extra cheese";
    name.setAttribute("aria-label", "Extra name");
    name.value = option.name || "";

    const price = document.createElement("input");
    price.type = "number";
    price.className = "item-option-price";
    price.min = "0";
    price.step = "0.01";
    price.placeholder = "0.00";
    price.setAttribute("aria-label", "Extra price in rand");
    price.value = option.price_delta === undefined || option.price_delta === null
        ? ""
        : Number(option.price_delta || 0).toFixed(2);

    const remove = document.createElement("button");
    remove.type = "button";
    remove.className = "optional-extra-remove-btn";
    remove.dataset.removeItemOption = "true";
    remove.setAttribute("aria-label", `Remove ${option.name || "this optional extra"}`);
    remove.title = "Remove extra";
    remove.innerHTML = '<i class="fa-solid fa-trash" aria-hidden="true"></i>';

    row.append(name, price, remove);
    return row;
};

const setProductOptionRows = (options = []) => {
    const list = document.getElementById("itemOptions");
    if (!list) return;
    const validOptions = Array.isArray(options) ? options : [];
    list.replaceChildren(...(validOptions.length ? validOptions.map(createProductOptionRow) : [createProductOptionRow()]));
};

const initializeAdminLive = async () => {
    const page = location.pathname.split("/").pop();
    setProductOptionRows();
    const loadingState = document.getElementById("adminLoadingState");
    const showLoadingError = (message) => {
        if (!loadingState) return;
        loadingState.classList.add("is-error");
        const status = loadingState.querySelector("[data-admin-loading-message]");
        if (status) status.textContent = message;
        const retry = loadingState.querySelector("[data-admin-loading-retry]");
        if (retry) retry.hidden = false;
    };
    loadingState?.querySelector("[data-admin-loading-retry]")?.addEventListener("click", () => location.reload());
    let initialDataLoadError = false;
    let isInitialPageLoad = true;
    let settingsActionInFlight = false;
    let settingsAction = null;
    const saveSettingsButton = document.getElementById("saveBtn");
    const discardSettingsButton = document.getElementById("discardBtn");
    const updateSettingsActionState = () => {
        const form = document.getElementById("adminApiSettingsForm");
        if (form) {
            form.inert = settingsActionInFlight;
            form.setAttribute("aria-busy", String(settingsActionInFlight));
        }
        if (saveSettingsButton) {
            saveSettingsButton.disabled = settingsActionInFlight || !form;
            saveSettingsButton.innerHTML = settingsAction === "saving"
                ? '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Saving…'
                : '<i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> Save changes';
        }
        if (discardSettingsButton) {
            discardSettingsButton.disabled = settingsActionInFlight || !form;
            discardSettingsButton.textContent = settingsAction === "discarding" ? "Reloading…" : "Discard";
        }
    };
    const loadScript = (src) => new Promise((resolve, reject) => {
        const script = document.createElement("script");
        script.src = src;
        script.onload = resolve;
        script.onerror = reject;
        document.head.appendChild(script);
    });

    try {
        if (typeof apiGet !== "function") {
            if (typeof API_BASE_URL === "undefined") {
                await loadScript("../public%20assets/js/config.js");
            }
            await loadScript("../public%20assets/js/api/api.js");
        }
    } catch {
        showLoadingError("Could not connect to the service. Check your connection and try again.");
        return;
    }

    const authResult = await apiGet("/auth/me");

    if (!authResult.success || !authResult.data) {
        if (authResult.status === 0 || authResult.status >= 500) {
            showLoadingError("Could not load your session. Check your connection and try again.");
            return;
        }
        location.href = "../pages/auth/login.html";
        return;
    }

    const role = String(authResult.data.role || "").toLowerCase();

    if (role !== "admin" && role !== "staff") {
        location.href = "../pages/auth/login.html";
        return;
    }

    if (role === "staff" && !STAFF_ALLOWED_PAGES.has(page)) {
        location.replace("orders.html");
        return;
    }


        // Notification and signed-in user menus
    const topbarRight = document.querySelector(".topbar-right");
    const notificationButton = document.querySelector(".notification-btn");
    const profile = document.querySelector(".admin-profile");

    const user = authResult.data.user || authResult.data;
    const userName = user.name || user.full_name || user.username || "Signed-in user";
    const userEmail = user.email || "";
    const userRole = String(user.role || role).toLowerCase();

    // Show the actual signed-in user
    if (profile) {
        const heading = profile.querySelector(".profile-info h4");
        const subtitle = profile.querySelector(".profile-info p");
        const avatar = profile.querySelector(".profile-image");

        if (heading) heading.textContent = userName;
        if (subtitle) {
            subtitle.textContent =
                userRole.charAt(0).toUpperCase() + userRole.slice(1);
        }
        if (avatar) avatar.textContent = userName.charAt(0).toUpperCase();

        profile.setAttribute("role", "button");
        profile.setAttribute("tabindex", "0");
        profile.setAttribute("aria-expanded", "false");
        profile.setAttribute("aria-label", "Open account menu");
    }

    // Create the notification panel
    let notificationPanel = document.getElementById("notificationPanel");

    if (!notificationPanel && topbarRight) {
        notificationPanel = document.createElement("div");
        notificationPanel.id = "notificationPanel";
        notificationPanel.className = "topbar-popover notification-panel";
        notificationPanel.innerHTML = `
            <h3>Notifications</h3>
            <p>New orders are checked while this dashboard is open. Allow browser notifications to receive alerts when it is in the background.</p>
            <div class="notification-settings-actions">
                <button type="button" id="enableStaffPushBtn">Enable pop-up alerts</button>
                <button type="button" id="enableStaffSoundBtn">Enable sound alerts</button>
            </div>
            <small id="staffNotificationHelp">Sound plays while the dashboard is open. Your device controls the sound for browser notifications.</small>
        `;
        topbarRight.appendChild(notificationPanel);
    }

    // Create the account dropdown
    let accountPanel = document.getElementById("accountPanel");

    if (!accountPanel && topbarRight) {
        accountPanel = document.createElement("div");
        accountPanel.id = "accountPanel";
        accountPanel.className = "topbar-popover account-panel";
        accountPanel.innerHTML = `
            <div class="account-panel-user">
                <strong class="account-user-name"></strong>
                <small class="account-user-email"></small>
                <small class="account-user-role"></small>
            </div>
            <button type="button" class="account-logout-btn">
                <i class="fa-solid fa-right-from-bracket"></i>
                Logout
            </button>
        `;
        accountPanel.querySelector(".account-user-name").textContent = userName;
        accountPanel.querySelector(".account-user-email").textContent = userEmail;
        accountPanel.querySelector(".account-user-role").textContent =
            userRole.charAt(0).toUpperCase() + userRole.slice(1);
        topbarRight.appendChild(accountPanel);
    }

    const closeTopbarPanels = () => {
        notificationPanel?.classList.remove("is-open");
        accountPanel?.classList.remove("is-open");
        profile?.setAttribute("aria-expanded", "false");
    };

    notificationButton?.addEventListener("click", (event) => {
        event.preventDefault();
        event.stopPropagation();

        const shouldOpen = !notificationPanel?.classList.contains("is-open");
        closeTopbarPanels();

        if (shouldOpen) {
            notificationPanel?.classList.add("is-open");
        }
    });

    const toggleAccountPanel = (event) => {
        event.preventDefault();
        event.stopPropagation();

        const shouldOpen = !accountPanel?.classList.contains("is-open");
        closeTopbarPanels();

        if (shouldOpen) {
            accountPanel?.classList.add("is-open");
            profile?.setAttribute("aria-expanded", "true");
        }
    };

    profile?.addEventListener("click", toggleAccountPanel);

    profile?.addEventListener("keydown", (event) => {
        if (event.key === "Enter" || event.key === " ") {
            toggleAccountPanel(event);
        }
    });

    document.addEventListener("click", (event) => {
        if (
            !event.target.closest(".notification-btn") &&
            !event.target.closest(".admin-profile") &&
            !event.target.closest(".topbar-popover")
        ) {
            closeTopbarPanels();
        }
    });

    document.addEventListener("keydown", (event) => {
        if (event.key === "Escape") closeTopbarPanels();
    });

    accountPanel?.querySelector(".account-logout-btn")?.addEventListener(
        "click",
        async () => {
            try {
                await apiPost("/auth/logout", {});
            } finally {
                location.href = "../pages/auth/login.html";
            }
        }
    );

    
        const paths = {
        "Dashboard": "dashboard.html",
        "All Orders": "orders.html",
        "Menu Items": "menu-items.html",
        "Categories": "categories.html",
        "Promotions": "promotions.html",
        "Customers": "customers.html",
        "Support Tickets": "support-tickets.html",
        "Staff & Users": "staff-users.html",
        "Reports": "reports.html",
        "Settings": "settings.html"
    };

    if (role === "staff") {
        Object.keys(paths).forEach((label) => {
            if (ADMIN_ONLY_PAGES.has(paths[label]) || !STAFF_ALLOWED_PAGES.has(paths[label])) {
                delete paths[label];
            }
        });
    }

    const labels = Object.keys(paths);


    const nav = document.querySelector(".sidebar-menu");
    if (nav) {
        nav.replaceChildren();
        labels.forEach((label) => {
            const link = document.createElement("a");
            link.className = "menu-item" + (paths[label] === page ? " active" : "");
            link.href = paths[label];
            if (paths[label] === page) link.setAttribute("aria-current", "page");
            const name = document.createElement("span");
            name.textContent = label;
            link.appendChild(name);
            nav.appendChild(link);
        });
    }

    const logout = document.querySelector(".sidebar-bottom .logout");
    logout?.addEventListener("click", async (event) => {
        event.preventDefault();
        await apiPost("/auth/logout", {});
        location.href = "../pages/auth/login.html";
    });

    const showResult = (result) => {
        if (!result?.success) {
            const errorMessage = result?.error || "The request could not be completed.";
            window.foodByKNotify?.(errorMessage, "error", 0);
            if (isInitialPageLoad) {
                initialDataLoadError = true;
            } else {
                const reportStatus = document.getElementById("liveReportStatus");
                if (reportStatus) {
                    reportStatus.textContent = errorMessage;
                    reportStatus.hidden = false;
                    reportStatus.classList.add("is-error");
                } else {
                    if (!window.foodByKNotify) alert(errorMessage);
                }
            }
            return false;
        }
        const reportStatus = document.getElementById("liveReportStatus");
        if (reportStatus) reportStatus.classList.remove("is-error");
        return true;
    };

    const installStaffPush = async () => {
        if (!navigator.serviceWorker || !window.PushManager || !window.isSecureContext) return false;
        try {
            const response = await apiGet("/push/public-key");
            if (!response?.success || !response.data?.enabled || !response.data.public_key) {
                window.foodByKNotify?.("Browser alerts are not configured on the service yet.", "error");
                return false;
            }
            const registration = await navigator.serviceWorker.register("/service-worker.js", { scope: "/" });
            if (Notification.permission !== "granted") return false;
            const existing = await registration.pushManager.getSubscription();
            const subscription = existing || await registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: decodeVapidKey(response.data.public_key)
            });
            const saved = await apiPost("/push/subscribe", { subscription: subscription.toJSON() });
            if (!saved?.success) {
                console.warn("Unable to save staff notification subscription.", saved?.error);
                if (requestPermission) window.foodByKNotify?.(saved?.error || "Unable to enable browser alerts.", "error");
                return false;
            }
            return true;
        } catch (error) {
            console.warn("Staff push notifications could not be enabled.", error);
            if (requestPermission) window.foodByKNotify?.("Unable to enable browser alerts. Try again from this dashboard.", "error");
            return false;
        }
    };
    document.getElementById("enableStaffPushBtn")?.addEventListener("click", async (event) => {
        event.currentTarget.disabled = true;
        if (!("Notification" in window)) {
            window.foodByKNotify?.("This browser does not support pop-up notifications.", "error");
            event.currentTarget.disabled = false;
            return;
        }
        let permission = Notification.permission;
        try {
            if (permission !== "granted" && permission !== "denied") {
                permission = await Notification.requestPermission();
            }
        } catch (_) {
            permission = "denied";
        }
        if (permission !== "granted") {
            window.foodByKNotify?.("Allow browser notifications to receive new order pop-ups.", "info");
            event.currentTarget.disabled = false;
            return;
        }
        const enabled = await installStaffPush();
        if (enabled) {
            event.currentTarget.textContent = "Pop-up alerts enabled";
            window.foodByKNotify?.("New order pop-up alerts are enabled on this device.", "success");
        }
        event.currentTarget.disabled = false;
    });
    document.getElementById("enableStaffSoundBtn")?.addEventListener("click", async (event) => {
        try {
            staffAudioContext ||= new AudioContext();
            await staffAudioContext.resume();
            staffSoundEnabled = true;
            localStorage.setItem("foodbyk-staff-sound", "on");
            playStaffOrderSound();
            event.currentTarget.textContent = "Sound alerts enabled";
        } catch (error) {
            window.foodByKNotify?.("Sound alerts are not available in this browser.", "error");
        }
    });
    const decodeVapidKey = (value) => {
        const padding = "=".repeat((4 - value.length % 4) % 4);
        const base64 = (value + padding).replace(/-/g, "+").replace(/_/g, "/");
        return Uint8Array.from(atob(base64), (character) => character.charCodeAt(0));
    };
    const setRefundFeedback = (message = "", state = "info") => {
        const feedback = document.getElementById("refundFeedback");
        if (!feedback) return;
        feedback.textContent = message;
        feedback.hidden = !message;
        feedback.dataset.state = state;
        if (message && state === "error") window.foodByKNotify?.(message, "error", 0);
    };
    const makeCell = (row, value) => {
        const cell = document.createElement("td");
        cell.textContent = value == null || value === "" ? "—" : String(value);
        row.appendChild(cell);
        return cell;
    };
    const setMessageRow = (body, text, columns) => {
        body.replaceChildren();
        const row = document.createElement("tr");
        const cell = document.createElement("td");
        cell.colSpan = columns;
        cell.textContent = text;
        row.appendChild(cell);
        body.appendChild(row);
    };
    const addAction = (cell, label, action, id) => {
        const button = document.createElement("button");
        button.type = "button";
        button.className = "action-btn";
        button.textContent = label;
        button.dataset.adminAction = action;
        button.dataset.id = String(id);
        cell.appendChild(button);
    };

    const loadDashboard = async () => {
        const [analytics, orders] = await Promise.all([
            apiGet("/staff/analytics"), apiGet("/staff/orders/incoming")
        ]);
        if (analytics.success) {
            const values = [analytics.data.pending_orders, analytics.data.orders_today,
                analytics.data.completed_today, "R" + Number(analytics.data.revenue_today).toFixed(2)];
            document.querySelectorAll(".stats-grid .stat-card h3").forEach((el, index) => {
                if (values[index] !== undefined) el.textContent = String(values[index]);
            });
        } else {
            showResult(analytics);
        }
        const body = document.getElementById("dashboardIncomingOrders");
        if (!body) return;
        if (!orders.success) {
            showResult(orders);
            setMessageRow(body, orders.error || "Unable to load incoming orders.", 7);
            return;
        }
        const records = (orders.data || []).filter((order) => order.status === "submitted");
        const pending = document.getElementById("dashboardPendingCount");
        if (pending) pending.textContent = String(records.length);
        if (!records.length) return setMessageRow(body, "There are no orders awaiting review.", 7);
        body.replaceChildren();
        records.slice(0, 5).forEach((order) => {
            const row = document.createElement("tr");
            const time = String(order.requested_window_start || "").match(/\d{2}:\d{2}/)?.[0] || "—";
            const basketMode = order.pricing_mode === "basket_cost_recovery";
            const total = Math.max(0, Number(order.subtotal || 0) + Number(order.service_fee_amount || 0) + Number(order.delivery_fee || 0)
                - (basketMode ? 0 : Number(order.locked_discount || 0) + Number(order.loyalty_points_redeemed || 0)
                    - Number(order.loyalty_points_refunded || 0)));
            [`#${order.id}`, order.customer_name || "Customer", order.fulfilment_type,
                time, "R" + total.toFixed(2), "Pending"].forEach((value) => makeCell(row, value));
            const action = document.createElement("td");
            const link = document.createElement("a");
            link.className = "action-btn";
            link.href = "orders.html";
            link.textContent = "Manage";
            action.appendChild(link);
            row.appendChild(action);
            body.appendChild(row);
        });
    };

    const loadReports = async () => {
        const period = document.getElementById("reportPeriod")?.value || "week";
        const result = await apiGet("/admin/analytics?period=" + encodeURIComponent(period));
        if (!showResult(result)) return;
        const data = result.data || {};
        const setText = (id, value) => { const el = document.getElementById(id); if (el) el.textContent = value; };
        setText("reportSales", "R" + Number(data.sales || 0).toFixed(2));
        setText("reportOrders", String(Number(data.orders || 0)));
        setText("reportOrdersCopy", String(Number(data.orders || 0)));
        setText("reportAverage", "R" + Number(data.average_paid_order || 0).toFixed(2));
        setText("reportPaidOrders", String(Number(data.paid_orders || 0)));
        const totalOrders = Math.max(0, Number(data.orders || 0));
        const paidOrders = Math.max(0, Number(data.paid_orders || 0));
        const conversionRate = totalOrders > 0 ? Math.min(100, Math.round(paidOrders / totalOrders * 100)) : 0;
        setText("reportUnpaidOrders", String(Math.max(0, totalOrders - paidOrders)));
        setText("reportConversionRate", `${conversionRate}%`);
        setText("reportConversionRateCopy", `${conversionRate}%`);
        const conversionRing = document.getElementById("reportConversionRing");
        if (conversionRing) {
            conversionRing.style.setProperty("--conversion-rate", `${conversionRate}%`);
            conversionRing.setAttribute("aria-label", `Payment completion: ${conversionRate} percent, ${paidOrders} successfully paid orders out of ${totalOrders}.`);
        }
        setText("reportPeriodRange", `${data.from || ""} – ${data.to || ""}`);

        const sales = data.sales_buckets || data.daily_sales || [];
        const chart = document.getElementById("salesChartBars");
        const axis = document.getElementById("salesAxis");
        if (chart) {
            const peak = Math.max(0, ...sales.map((item) => Number(item.sales || 0)));
            const scale = peak > 0 ? Math.ceil(peak / 4 / 100) * 100 : 1;
            chart.replaceChildren();
            sales.forEach((item) => {
                const bucket = String(item.bucket || item.date || "");
                const amount = Number(item.sales || 0);
                const column = document.createElement("div");
                column.className = "chart-column";
                column.title = `${bucket}: R${amount.toFixed(2)} sales, ${Number(item.paid_orders || 0)} paid orders`;
                column.tabIndex = 0;
                column.setAttribute("aria-label", `${bucket}: R${amount.toFixed(2)} paid revenue from ${Number(item.paid_orders || 0)} successful charges`);
                const bar = document.createElement("div");
                bar.className = "chart-bar";
                bar.style.height = `${peak > 0 ? Math.max(amount > 0 ? 2 : 0, amount / (scale * 4) * 100) : 0}%`;
                const label = document.createElement("span");
                if (data.period === "today") label.textContent = bucket.slice(11, 13);
                else if (data.period === "year") label.textContent = new Date(`${bucket}-01T00:00:00`).toLocaleString([], { month: "short" });
                else label.textContent = new Date(`${bucket}T00:00:00`).toLocaleDateString([], { day: "numeric", month: "short" });
                column.append(bar, label);
                chart.appendChild(column);
            });
            if (!sales.length) {
                const empty = document.createElement("p"); empty.className = "sf-empty"; empty.textContent = "No sales data for this period."; chart.appendChild(empty);
            }
            if (axis) {
                axis.replaceChildren();
                for (let step = 4; step >= 0; step--) {
                    const label = document.createElement("span");
                    label.textContent = step === 0 ? "R0" : `R${(scale * step).toLocaleString()}`;
                    axis.appendChild(label);
                }
            }
        }

        const productList = document.getElementById("topProductsList");
        if (productList) {
            productList.replaceChildren();
            const topProducts = data.top_products || [];
            const maximumUnits = Math.max(1, ...topProducts.map((product) => Number(product.units || 0)));
            topProducts.forEach((product, index) => {
                const item = document.createElement("article"); item.className = "report-ranking-item";
                const rank = document.createElement("span"); rank.className = "report-rank"; rank.textContent = String(index + 1); rank.setAttribute("aria-label", `Rank ${index + 1}`);
                const media = document.createElement("div"); media.className = "report-product-media";
                const fallbackIcon = document.createElement("i"); fallbackIcon.className = "fa-solid fa-burger"; fallbackIcon.setAttribute("aria-hidden", "true"); media.appendChild(fallbackIcon);
                const imageUrl = String(product.image_url || "").trim();
                if (imageUrl) {
                    try {
                        const safeImageUrl = new URL(imageUrl, window.location.href);
                        if (["http:", "https:"].includes(safeImageUrl.protocol)) {
                            const image = document.createElement("img"); image.src = safeImageUrl.href; image.alt = ""; image.loading = "lazy"; image.decoding = "async"; image.referrerPolicy = "no-referrer";
                            image.addEventListener("error", () => { image.remove(); media.appendChild(fallbackIcon); }, { once: true });
                            media.replaceChildren(image);
                        }
                    } catch (_) {}
                }
                const copy = document.createElement("div"); copy.className = "report-item-copy";
                const name = document.createElement("strong"); name.textContent = String(product.name || "Menu item");
                const units = Number(product.units || 0); const sales = Number(product.sales || 0);
                const details = document.createElement("span"); details.textContent = `${units.toLocaleString()} ${units === 1 ? "unit" : "units"} sold`;
                copy.append(name, details);
                const value = document.createElement("div"); value.className = "report-item-value";
                const valueAmount = document.createElement("strong"); valueAmount.textContent = `R${sales.toFixed(2)}`;
                const valueLabel = document.createElement("span"); valueLabel.textContent = "item sales";
                value.append(valueAmount, valueLabel);
                const track = document.createElement("div"); track.className = "report-rank-track"; track.setAttribute("role", "meter"); track.setAttribute("aria-label", `${units} units sold`); track.setAttribute("aria-valuemin", "0"); track.setAttribute("aria-valuemax", String(maximumUnits)); track.setAttribute("aria-valuenow", String(units));
                const fill = document.createElement("div"); fill.className = "report-rank-fill"; fill.style.width = `${Math.max(0, Math.min(100, units / maximumUnits * 100))}%`; track.appendChild(fill);
                item.append(rank, media, copy, value, track); productList.appendChild(item);
            });
            if (!topProducts.length) {
                const empty = document.createElement("div"); empty.className = "report-section-empty";
                const icon = document.createElement("i"); icon.className = "fa-solid fa-burger"; icon.setAttribute("aria-hidden", "true");
                const text = document.createElement("span"); text.textContent = "No paid menu item sales in this period.";
                empty.append(icon, text); productList.appendChild(empty);
            }
        }

        const promotionList = document.getElementById("topPromotionsList");
        if (promotionList) {
            promotionList.replaceChildren();
            const promotions = data.top_promotions || [];
            const maximumPromotionSales = Math.max(1, ...promotions.map((promotion) => Number(promotion.sales || 0)));
            const promotionTypes = { percentage: "Percentage off", fixed_amount: "Fixed amount off", buy_one_get_one: "Buy one, get one", free_delivery: "Legacy delivery offer" };
            promotions.forEach((promotion) => {
                const item = document.createElement("article"); item.className = "promotion-report-item";
                const head = document.createElement("div"); head.className = "promotion-report-head";
                const icon = document.createElement("span"); icon.className = "promotion-report-icon";
                const glyph = document.createElement("i"); glyph.className = "fa-solid fa-ticket"; glyph.setAttribute("aria-hidden", "true"); icon.appendChild(glyph);
                const name = document.createElement("div"); name.className = "promotion-report-name";
                const code = document.createElement("strong"); code.textContent = String(promotion.code || "Promotion");
                const type = document.createElement("span"); type.textContent = promotionTypes[promotion.discount_type] || "Promotion offer";
                name.append(code, type);
                const badge = document.createElement("span"); badge.className = "promotion-report-badge"; badge.textContent = "PAID ORDERS";
                head.append(icon, name, badge);
                const metrics = document.createElement("div"); metrics.className = "promotion-report-metrics";
                [["Paid uses", Number(promotion.uses || 0).toLocaleString()], ["Customer savings", `R${Number(promotion.discounts_given || 0).toFixed(2)}`], ["Charged sales", `R${Number(promotion.sales || 0).toFixed(2)}`]].forEach(([labelText, valueText]) => {
                    const metric = document.createElement("div"); const label = document.createElement("span"); label.textContent = labelText; const value = document.createElement("strong"); value.textContent = valueText; metric.append(label, value); metrics.appendChild(metric);
                });
                const sales = Number(promotion.sales || 0);
                const track = document.createElement("div"); track.className = "promotion-report-track"; track.setAttribute("role", "meter"); track.setAttribute("aria-label", `Charged sales R${sales.toFixed(2)}`); track.setAttribute("aria-valuemin", "0"); track.setAttribute("aria-valuemax", String(maximumPromotionSales)); track.setAttribute("aria-valuenow", String(sales));
                const fill = document.createElement("div"); fill.className = "promotion-report-fill"; fill.style.width = `${Math.max(0, Math.min(100, sales / maximumPromotionSales * 100))}%`; track.appendChild(fill);
                item.append(head, metrics, track); promotionList.appendChild(item);
            });
            if (!promotions.length) {
                const empty = document.createElement("div"); empty.className = "report-section-empty";
                const icon = document.createElement("i"); icon.className = "fa-solid fa-ticket"; icon.setAttribute("aria-hidden", "true");
                const text = document.createElement("span"); text.textContent = "No paid promotion uses in this period.";
                empty.append(icon, text); promotionList.appendChild(empty);
            }
        }
        if (typeof window.renderAdditionalReports === "function") window.renderAdditionalReports(data);
    };

    const loadCategories = async () => {
        const [result, productResult] = await Promise.all([apiGet("/admin/categories"), apiGet("/admin/products")]);
        if (!showResult(result) || !showResult(productResult)) return;
        const body = document.querySelector("#categoryTable tbody");
        if (!body) return;
        body.replaceChildren();
        result.data.forEach((category) => {
            const row = document.createElement("tr");
            row.dataset.id = category.id;
            makeCell(row, category.name);
            makeCell(row, category.description);
            makeCell(row, productResult.data.filter((product) => Number(product.category_id) === Number(category.id)).length);
            makeCell(row, "Active");
            const actions = document.createElement("td");
            addAction(actions, "Edit", "category-edit", category.id);
            addAction(actions, "Delete", "category-delete", category.id);
            row.appendChild(actions);
            body.appendChild(row);
        });
        const total = document.getElementById("totalCategories");
        if (total) total.textContent = String(result.data.length);
        const active = document.getElementById("activeCategories");
        if (active) active.textContent = String(result.data.length);
        window.adminCategories = result.data;
    };

    const applyMenuFilters = () => {
        const query = (document.getElementById("menuSearch")?.value || "").trim().toLowerCase();
        const category = document.querySelector(".menu-filter-btn.active")?.dataset.category || "all";
        const availability = document.getElementById("menuAvailabilityFilter")?.value || "all";
        document.querySelectorAll("#menuGrid .menu-card").forEach((card) => {
            const matchesText = card.textContent.toLowerCase().includes(query);
            const matchesCategory = category === "all" || card.dataset.category === category;
            const unavailable = Boolean(card.querySelector(".availability.unavailable"));
            const matchesAvailability = availability === "all"
                || (availability === "unavailable") === unavailable;
            card.hidden = !(matchesText && matchesCategory && matchesAvailability);
        });
    };

    const loadProducts = async () => {
        const productEndpoint = role === "staff" ? "/staff/products" : "/admin/products";
        const categoryEndpoint = role === "staff" ? "/categories" : "/admin/categories";
        const [productResult, categoryResult] = await Promise.all([apiGet(productEndpoint), apiGet(categoryEndpoint)]);
        if (!showResult(productResult) || !showResult(categoryResult)) return;
        const grid = document.getElementById("menuGrid");
        const addMenuButton = document.getElementById("addMenuBtn");
        if (addMenuButton) addMenuButton.hidden = role !== "admin";
        const title = document.querySelector(".menu-page-header h3");
        const description = document.querySelector(".menu-description");
        if (role === "staff") {
            if (title) title.textContent = "Menu Availability";
            if (description) description.textContent = "Mark menu items available or unavailable.";
        }
        const categoryNames = new Map(categoryResult.data.map((category) => [Number(category.id), category.name]));
        const categorySelect = document.getElementById("itemCategory");
        if (categorySelect) {
            categorySelect.replaceChildren(new Option("Select category", ""));
            categoryResult.data.forEach((category) => categorySelect.add(new Option(category.name, category.id)));
        }
        const filterButtons = document.querySelector(".menu-filter-buttons");
        if (filterButtons) {
            filterButtons.replaceChildren();
            const all = document.createElement("button");
            all.type = "button"; all.className = "menu-filter-btn active"; all.dataset.category = "all"; all.textContent = "All";
            filterButtons.appendChild(all);
            categoryResult.data.forEach((category) => {
                const button = document.createElement("button");
                button.type = "button"; button.className = "menu-filter-btn"; button.dataset.category = String(category.id); button.textContent = category.name;
                filterButtons.appendChild(button);
            });
        }
        if (!grid) return;
        grid.replaceChildren();
        productResult.data.forEach((product) => {
            const card = document.createElement("article");
            card.className = "menu-card";
            card.dataset.id = product.id;
            card.dataset.category = String(product.category_id);
            const imageContainer = document.createElement("div");
            imageContainer.className = "menu-image";
            const image = document.createElement("img");
            image.src = product.image_url || "";
            image.alt = product.name;
            const status = document.createElement("span");
            status.className = `availability ${product.is_available ? "available" : "unavailable"}`;
            status.textContent = product.is_available ? "Available" : "Unavailable";
            imageContainer.append(image, status);
            const content = document.createElement("div");
            content.className = "menu-card-content";
            const category = document.createElement("p");
            category.className = "menu-category";
            category.textContent = categoryNames.get(Number(product.category_id)) || "MENU ITEM";
            const title = document.createElement("h3");
            title.textContent = product.name;
            const description = document.createElement("p");
            description.className = "menu-description";
            description.textContent = product.description || "";
            const price = document.createElement("p");
            price.className = "menu-price";
            price.textContent = role === "admin"
                ? (product.pricing_mode === "basket_cost_recovery"
                    ? `Base R${Number(product.base_price).toFixed(2)} · Menu R${Number(product.selling_price).toFixed(2)} (embedded commission; service fee may apply)`
                    : `Base R${Number(product.base_price).toFixed(2)} · Current R${Number(product.selling_price).toFixed(2)}`)
                : `R${Number(product.price).toFixed(2)}`;
            if (role === "admin" && product.commission_status !== "active"
                && Number(product.proposed_selling_price) !== Number(product.selling_price)) {
                const proposed = document.createElement("small");
                proposed.textContent = `Commission disabled · enabled price would be R${Number(product.proposed_selling_price).toFixed(2)}`;
                proposed.className = "menu-price-proposal";
                price.appendChild(document.createElement("br"));
                price.appendChild(proposed);
            }
            const actions = document.createElement("div");
            actions.className = "menu-card-actions";
            const edit = document.createElement("button");
            edit.type = "button"; edit.className = "edit-menu-btn"; edit.textContent = "Edit"; edit.dataset.adminAction = "product-edit"; edit.dataset.id = product.id;
            const availability = document.createElement("button");
            availability.type = "button"; availability.className = `availability-btn${product.is_available ? "" : " unavailable-btn"}`;
            availability.textContent = product.is_available ? "Mark unavailable" : "Mark available";
            availability.dataset.adminAction = "product-toggle"; availability.dataset.id = product.id;
            const remove = document.createElement("button");
            remove.type = "button"; remove.className = "delete-menu-btn"; remove.textContent = "Remove"; remove.dataset.adminAction = "product-delete"; remove.dataset.id = product.id;
            if (role === "admin") actions.append(edit);
            actions.append(availability);
            if (role === "admin") actions.append(remove);
            content.append(category, title, description);
            const optionNames = (product.options || []).filter((option) => option.is_available).map((option) => option.name);
            if (optionNames.length) {
                const extras = document.createElement("p");
                extras.className = "menu-description menu-option-summary";
                extras.textContent = `Extras: ${optionNames.join(", ")}`;
                content.appendChild(extras);
            }
            content.append(price, actions);
            card.append(imageContainer, content);
            grid.appendChild(card);
        });
        const counter = document.getElementById("totalMenuItems");
        if (counter) counter.textContent = String(productResult.data.length);
        window.adminProducts = productResult.data;
        applyMenuFilters();
    };

    const loadPromotions = async () => {
        const [result, productsResult] = await Promise.all([apiGet("/admin/promotions"), apiGet("/admin/products")]);
        if (!showResult(result)) return;
        const promotionProducts = document.getElementById("promotionProducts");
        if (promotionProducts && productsResult.success) {
            const products = Array.isArray(productsResult.data) ? productsResult.data : [];
            promotionProducts.replaceChildren(...products
                .filter((product) => product.status === "active")
                .map((product) => new Option(`${product.name} · ${money(product.selling_price ?? product.base_price)}`, String(product.id))));
        }
        const body = document.getElementById("promotionTableBody");
        if (!body) return;
        body.replaceChildren();
        const currentPromotions = result.data.filter((promo) => promo.discount_type !== "free_delivery");
        currentPromotions.forEach((promo) => {
            const row = document.createElement("tr");
            row.dataset.id = promo.id;
            makeCell(row, promo.code);
            const value = Number(promo.discount_value || 0);
            const offer = promo.discount_type === "percentage" ? `${value}% off`
                : promo.discount_type === "fixed_amount" ? `${money(value)} off`
                : promo.discount_type === "buy_one_get_one" ? "Buy one, get one free per paid item"
                : promo.discount_type;
            makeCell(row, offer);
            makeCell(row, promo.target_product_names?.length ? promo.target_product_names.join(", ") : "Whole order");
            makeCell(row, promo.start_date);
            makeCell(row, promo.end_date);
            makeCell(row, promo.is_active ? "Active" : "Inactive");
            const actions = document.createElement("td");
            addAction(actions, "Edit", "promotion-edit", promo.id);
            addAction(actions, promo.is_active ? "Deactivate" : "Activate", "promotion-toggle", promo.id);
            row.appendChild(actions);
            body.appendChild(row);
        });
        const setCount = (id, value) => { const el = document.getElementById(id); if (el) el.textContent = String(value); };
        setCount("totalPromotions", currentPromotions.length);
        setCount("activePromotions", currentPromotions.filter((promo) => Boolean(Number(promo.is_active))).length);
        setCount("inactivePromotions", currentPromotions.filter((promo) => !Boolean(Number(promo.is_active))).length);
        window.adminPromotions = currentPromotions;
    };

    const loadStaff = async () => {
        const result = await apiGet("/admin/staff");
        if (!showResult(result)) return;
        const body = document.getElementById("userTableBody");
        if (!body) return;
        body.replaceChildren();
        result.data.forEach((staff) => {
            const row = document.createElement("tr");
            row.dataset.id = staff.id;
            row.dataset.role = staff.role;
            row.dataset.status = Number(staff.is_active) ? "active" : "inactive";
            makeCell(row, staff.full_name);
            makeCell(row, staff.email);
            makeCell(row, staff.role);
            makeCell(row, "—");
            makeCell(row, staff.is_active ? "Active" : "Inactive");
            const actions = document.createElement("td");
            if (staff.role === "staff") {
                addAction(actions, "Edit", "staff-edit", staff.id);
                addAction(actions, staff.is_active ? "Deactivate" : "Activate", "staff-toggle", staff.id);
            }
            row.appendChild(actions);
            body.appendChild(row);
        });
        const setCount = (id, value) => { const el = document.getElementById(id); if (el) el.textContent = String(value); };
        setCount("totalUsers", result.data.length);
        setCount("activeUsers", result.data.filter((user) => Boolean(Number(user.is_active))).length);
        setCount("staffMembers", result.data.filter((user) => user.role === "staff").length);
        window.adminStaff = result.data;
    };

    const loadCustomers = async () => {
        const result = await apiGet("/admin/customers");
        if (!showResult(result)) return;
        const body = document.getElementById("customerTableBody");
        if (!body) return;
        body.replaceChildren();
        result.data.forEach((customer) => {
            const row = document.createElement("tr");
            row.dataset.id = customer.id;
            row.dataset.status = Number(customer.is_active) ? "active" : "inactive";
            makeCell(row, customer.full_name); makeCell(row, customer.email); makeCell(row, customer.phone);
            makeCell(row, customer.order_count); makeCell(row, "R" + Number(customer.total_spent).toFixed(2));
            makeCell(row, customer.is_active ? "Active" : "Inactive");
            const actions = document.createElement("td");
            addAction(actions, "View", "customer-view", customer.id);
            addAction(actions, customer.is_active ? "Deactivate" : "Activate", "customer-toggle", customer.id);
            row.appendChild(actions); body.appendChild(row);
        });
        const setCount = (id, value) => { const el = document.getElementById(id); if (el) el.textContent = String(value); };
        setCount("totalCustomers", result.data.length);
        setCount("activeCustomers", result.data.filter((user) => Boolean(Number(user.is_active))).length);
        setCount("newCustomers", result.data.filter((user) => String(user.created_at || "").slice(0, 10) === new Date().toISOString().slice(0, 10)).length);
        window.adminCustomers = result.data;
    };

    const loadSupportTickets = async (silent = false) => {
        const status = document.getElementById("supportStatusFilter")?.value || "all";
        const result = await apiGet(`/admin/support/tickets?status=${encodeURIComponent(status)}`);
        if (!result?.success) { if (!silent) showResult(result); return; }
        const body = document.getElementById("supportTicketRows");
        if (!body) return;
        body.replaceChildren();
        if (!result.data?.length) {
            const row = document.createElement("tr");
            const empty = document.createElement("td");
            empty.colSpan = 8;
            empty.textContent = status === "all" ? "No support tickets have been submitted yet." : `No ${status.replaceAll("_", " ")} tickets.`;
            row.appendChild(empty);
            body.appendChild(row);
            return;
        }
        result.data.forEach((ticket) => {
            const row = document.createElement("tr");
            [ticket.id, ticket.full_name, ticket.email, ticket.category, ticket.subject, ticket.status.replaceAll("_", " "), ticket.updated_at].forEach((value) => makeCell(row, value));
            const actions = document.createElement("td");
            addAction(actions, "Open", "support-ticket-open", ticket.id);
            row.appendChild(actions);
            body.appendChild(row);
        });
    };

    const openSupportTicket = async (ticketId) => {
        const result = await apiGet(`/admin/support/tickets/${ticketId}`);
        if (!showResult(result)) return;
        const ticket = result.data;
        const panel = document.getElementById("supportTicketDetail");
        panel.replaceChildren();
        const title = document.createElement("h3"); title.textContent = `#${ticket.id} · ${ticket.subject}`;
        const customer = document.createElement("p"); customer.textContent = `${ticket.full_name} (${ticket.email}) · ${ticket.category}`;
        if (ticket.related_order_id) customer.append(document.createTextNode(` · Order #${ticket.related_order_id}`));
        if (ticket.related_product_id) customer.append(document.createTextNode(` · Menu item #${ticket.related_product_id}`));
        const message = document.createElement("p"); message.className = "support-admin-message"; message.textContent = ticket.message;
        const statusForm = document.createElement("form"); statusForm.id = "supportTicketStatusForm"; statusForm.dataset.ticketId = ticket.id;
        const statusLabel = document.createElement("label"); statusLabel.textContent = "Status ";
        const statusSelect = document.createElement("select"); statusSelect.name = "status";
        [["open", "Open"], ["in_progress", "In progress"], ["resolved", "Resolved"], ["closed", "Closed"]].forEach(([value, label]) => { const option = document.createElement("option"); option.value = value; option.textContent = label; option.selected = ticket.status === value; statusSelect.appendChild(option); });
        statusLabel.appendChild(statusSelect);
        const saveStatus = document.createElement("button"); saveStatus.type = "submit"; saveStatus.className = "save-menu-btn"; saveStatus.textContent = "Update status";
        statusForm.append(statusLabel, saveStatus);
        const replies = document.createElement("div"); replies.className = "support-admin-replies";
        (ticket.replies || []).forEach((reply) => { const item = document.createElement("article"); const by = document.createElement("strong"); by.textContent = `${reply.responder_name} · ${reply.created_at}`; const text = document.createElement("p"); text.textContent = reply.reply_message; item.append(by, text); replies.appendChild(item); });
        const replyForm = document.createElement("form"); replyForm.id = "supportTicketReplyForm"; replyForm.dataset.ticketId = ticket.id;
        const replyLabel = document.createElement("label"); replyLabel.textContent = "Reply to customer";
        const replyInput = document.createElement("textarea"); replyInput.name = "message"; replyInput.required = true; replyInput.maxLength = 5000; replyInput.rows = 4;
        const sendReply = document.createElement("button"); sendReply.type = "submit"; sendReply.className = "save-menu-btn"; sendReply.textContent = "Send reply";
        replyLabel.appendChild(replyInput); replyForm.append(replyLabel, sendReply);
        panel.append(title, customer, message, statusForm, replies, replyForm);
        panel.hidden = false;
    };

    let ordersView = "all";
    let orderOffset = 0;
    let orderLoadVersion = 0;
    let ordersLastSuccessfulRefresh = null;
    let ordersPendingCount = null;
    const orderPageSize = 50;
    const updateOrdersLiveStatus = (state = "current") => {
        const toolbar = document.querySelector(".orders-live-toolbar");
        const status = document.getElementById("ordersLiveStatus");
        const count = document.getElementById("awaitingOrdersFilterCount");
        if (!toolbar || !status) return;
        toolbar.classList.toggle("is-refreshing", state === "refreshing");
        toolbar.classList.toggle("is-error", state === "error");
        toolbar.setAttribute("aria-busy", String(state === "refreshing"));
        if (ordersPendingCount !== null && count) count.textContent = String(ordersPendingCount);
        if (state === "refreshing") {
            status.textContent = "Refreshing orders…";
            return;
        }
        if (state === "error") {
            status.textContent = ordersLastSuccessfulRefresh
                ? `Could not refresh. Last updated ${ordersLastSuccessfulRefresh}.`
                : "Could not load orders. Try refreshing.";
            return;
        }
        if (!ordersLastSuccessfulRefresh) {
            status.textContent = "Live order updates are on.";
            return;
        }
        const pendingText = ordersPendingCount === null
            ? ""
            : `${ordersPendingCount} order${ordersPendingCount === 1 ? "" : "s"} need review · `;
        status.textContent = `${pendingText}updated ${ordersLastSuccessfulRefresh}`;
    };
    const displayOrderDate = (value) => {
        const datePart = String(value || "").slice(0, 10);
        const parts = datePart.split("-").map(Number);
        if (parts.length !== 3 || parts.some((part) => !Number.isFinite(part))) return "—";
        const date = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2]));
        return Number.isNaN(date.getTime()) ? "—" : date.toLocaleDateString([], {
            day: "numeric", month: "short", year: "numeric", timeZone: "UTC"
        });
    };
    const orderWaitingTime = (createdAt) => {
        const raw = String(createdAt || "").trim();
        if (!raw) return "";
        const normalized = raw.includes("T") ? raw : raw.replace(" ", "T");
        const timestamp = new Date(/[zZ]|[+-]\d\d:\d\d$/.test(normalized) ? normalized : `${normalized}Z`).getTime();
        if (!Number.isFinite(timestamp)) return "";
        const minutes = Math.max(0, Math.floor((Date.now() - timestamp) / 60000));
        if (minutes < 1) return "Just arrived";
        if (minutes < 60) return `Waiting ${minutes}m`;
        const hours = Math.floor(minutes / 60);
        const remainder = minutes % 60;
        return `Waiting ${hours}h${remainder ? ` ${remainder}m` : ""}`;
    };

    let staffOrderPoller = null;
    let lastStaffOrderIds = new Set();
    let staffAcknowledgementInFlight = false;
    let staffAudioContext = null;
    let staffSoundEnabled = false;
    try { staffSoundEnabled = localStorage.getItem("foodbyk-staff-sound") === "on"; } catch (_) {}
    const playStaffOrderSound = () => {
        if (!staffSoundEnabled || !staffAudioContext || staffAudioContext.state !== "running") return;
        const startAt = staffAudioContext.currentTime;
        [880, 1175].forEach((frequency, index) => {
            const oscillator = staffAudioContext.createOscillator();
            const gain = staffAudioContext.createGain();
            oscillator.type = "sine";
            oscillator.frequency.value = frequency;
            gain.gain.setValueAtTime(0.0001, startAt + index * 0.16);
            gain.gain.exponentialRampToValueAtTime(0.16, startAt + index * 0.16 + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.0001, startAt + index * 0.16 + 0.24);
            oscillator.connect(gain); gain.connect(staffAudioContext.destination);
            oscillator.start(startAt + index * 0.16);
            oscillator.stop(startAt + index * 0.16 + 0.25);
        });
    };
    document.addEventListener("pointerdown", () => {
        if (!staffSoundEnabled || staffAudioContext) return;
        try { staffAudioContext = new AudioContext(); staffAudioContext.resume().catch(() => {}); } catch (_) {}
    }, { passive: true });
    const checkUnacknowledgedStaffOrders = async () => {
        if (role !== "staff") return;
        const result = await apiGet("/staff/orders/unacknowledged");
        if (!result?.success || !Array.isArray(result.data)) return;
        const pending = result.data;
        if (pending.length) {
            const foreground = document.visibilityState === "visible" && document.hasFocus();
            if (foreground) {
                if (lastStaffOrderIds.size === 0 || pending.some((order) => !lastStaffOrderIds.has(String(order.id)))) playStaffOrderSound();
                for (const order of pending) {
                    if (lastStaffOrderIds.has(String(order.id))) continue;
                    lastStaffOrderIds.add(String(order.id));
                    await apiPost(`/staff/orders/${order.id}/acknowledge`, {}).catch(() => null);
                    const notice = document.createElement("div");
                    notice.className = "staff-order-alert";
                    notice.setAttribute("role", "alert");
                    const text = document.createElement("span");
                    text.textContent = `New order #${order.id} from ${order.customer_name || "a customer"} needs review.`;
                    const link = document.createElement("a"); link.href = `orders.html?order=${encodeURIComponent(order.id)}`; link.textContent = "Open order";
                    notice.append(text, link); document.body.appendChild(notice);
                    window.setTimeout(() => notice.remove(), 10000);
                    break;
                }
            } else {
                await navigator.serviceWorker?.ready.then((registration) => registration.showNotification("Food by K: New order", {
                    body: `${pending.length} order${pending.length === 1 ? "" : "s"} need${pending.length === 1 ? "s" : ""} review. Tap to open staff orders.`,
                    icon: "/images/logo-mark.png", badge: "/images/logo-mark.png", tag: "foodbyk-pending-orders",
                    renotify: true, requireInteraction: true, data: { url: "/admin/orders.html" }
                })).catch(() => {});
            }
        }
        const pendingIds = new Set(pending.map((order) => String(order.id)));
        lastStaffOrderIds = new Set([...lastStaffOrderIds].filter((id) => pendingIds.has(id)));
    };

    const loadOrders = async () => {
        const requestVersion = ++orderLoadVersion;
        updateOrdersLiveStatus("refreshing");
        const orderQuery = new URLSearchParams({
            view: ordersView,
            limit: String(orderPageSize),
            offset: String(orderOffset)
        });
        const [result, analytics] = await Promise.all([
            apiGet(`/staff/orders?${orderQuery.toString()}`),
            apiGet("/staff/analytics")
        ]);
        if (requestVersion !== orderLoadVersion) return;
        if (analytics.success) {
            const summary = analytics.data || {};
            ordersPendingCount = Number(summary.pending_orders ?? 0);
            const setMetric = (id, value) => {
                const element = document.getElementById(id);
                if (element) element.textContent = String(value);
            };
            setMetric("ordersTodayMetric", summary.orders_today ?? 0);
            setMetric("ordersPendingMetric", summary.pending_orders ?? 0);
            setMetric("ordersCompletedMetric", summary.completed_today ?? 0);
            setMetric("ordersPaidTodayMetric", "R" + Number(summary.revenue_today || 0).toFixed(2));
            setMetric("ordersPendingBadge", summary.pending_orders ?? 0);
        } else {
            showResult(analytics);
        }
        if (!showResult(result)) {
            if (requestVersion === orderLoadVersion) updateOrdersLiveStatus("error");
            return;
        }
        if (requestVersion === orderLoadVersion) {
            ordersLastSuccessfulRefresh = new Intl.DateTimeFormat("en-ZA", {
                hour: "2-digit", minute: "2-digit", timeZone: "Africa/Johannesburg"
            }).format(new Date());
            updateOrdersLiveStatus("current");
        }
        const body = document.querySelector("#ordersTable tbody");
        if (!body) return;
        body.replaceChildren();
        const page = Array.isArray(result.data)
            ? { orders: result.data, total: result.data.length }
            : (result.data || {});
        const records = Array.isArray(page.orders) ? page.orders : [];
        const total = Number(page.total ?? records.length);
        const start = records.length ? orderOffset + 1 : 0;
        const end = orderOffset + records.length;
        const pageSummary = document.getElementById("ordersPageSummary");
        if (pageSummary) pageSummary.textContent = total ? `Showing ${start}–${end} of ${total} orders` : "No orders to show";
        const previousPage = document.getElementById("ordersPreviousPage");
        const nextPage = document.getElementById("ordersNextPage");
        if (previousPage) previousPage.disabled = orderOffset <= 0;
        if (nextPage) nextPage.disabled = end >= total;
        if (!records.length) {
            setMessageRow(body, ordersView === "today"
                ? "There are no orders due and placed today."
                : "No orders were found.", 8);
            window.adminOrders = [];
            return;
        }
        records.forEach((order) => {
            const row = document.createElement("tr");
            row.dataset.status = order.status === "submitted" ? "awaiting" : order.status;
            row.dataset.id = order.id;
            const requested = order.confirmed_window_start || order.requested_window_start;
            makeCell(row, `#${order.id}`); makeCell(row, order.customer_name || "Customer");
            makeCell(row, String(order.fulfilment_type || "").replaceAll("_", " "));
            makeCell(row, displayOrderDate(order.placed_at_local || order.created_at));
            makeCell(row, requested ? new Date(requested).toLocaleString([], { dateStyle: "medium", timeStyle: "short" }) : "—");
            const basketMode = order.pricing_mode === "basket_cost_recovery";
            const total = order.total ?? Math.max(0, Number(order.subtotal || 0) + Number(order.service_fee_amount || 0) + Number(order.delivery_fee || 0)
                - (basketMode ? 0 : Number(order.locked_discount || 0) + Number(order.loyalty_points_redeemed || 0)
                    - Number(order.loyalty_points_refunded || 0)));
            makeCell(row, "R" + Number(total).toFixed(2));
            const statusCell = document.createElement("td");
            const statusLabel = document.createElement("span");
            statusLabel.className = `order-status-label${order.status === "submitted" ? " is-awaiting" : ""}`;
            statusLabel.textContent = String(order.status || "unknown").replaceAll("_", " ");
            statusCell.appendChild(statusLabel);
            if (order.status === "submitted") {
                const waiting = orderWaitingTime(order.created_at);
                if (waiting) {
                    const waitingLabel = document.createElement("small");
                    waitingLabel.className = "order-waiting-time";
                    waitingLabel.textContent = waiting;
                    statusCell.appendChild(waitingLabel);
                }
            }
            row.appendChild(statusCell);
            const actions = document.createElement("td");
            addAction(actions, order.status === "submitted" ? "Review" : "View / Manage", "order-review", order.id);
            row.appendChild(actions); body.appendChild(row);
        });
        const activeStatusFilter = document.querySelector(".filter-btn.active")?.dataset.filter || "all";
        const searchText = (document.getElementById("orderSearch")?.value || "").trim().toLowerCase();
        body.querySelectorAll("tr[data-id]").forEach((row) => {
            row.hidden = (activeStatusFilter !== "all" && row.dataset.status !== activeStatusFilter)
                || !row.textContent.toLowerCase().includes(searchText);
        });
        window.adminOrders = records;
        const requestedOrder = new URLSearchParams(window.location.search).get("order");
        if (requestedOrder && !window.foodByKOpenedOrder) {
            const openButton = document.querySelector(`[data-admin-action="order-review"][data-id="${CSS.escape(requestedOrder)}"]`);
            if (openButton) { window.foodByKOpenedOrder = requestedOrder; openButton.click(); }
        }
    };

    let currentReviewOrderId = null;
    let currentReviewData = null;
    let currentRefundEligibility = null;
    let orderEditProducts = [];
    const money = (value) => "R" + Number(value || 0).toFixed(2);
    const displayDateTime = (value) => {
        if (!value) return "—";
        const date = new Date(String(value).replace(" ", "T"));
        return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleString([], { dateStyle: "medium", timeStyle: "short" });
    };
    const setText = (id, value) => {
        const element = document.getElementById(id);
        if (element) element.textContent = value == null || value === "" ? "—" : String(value);
    };

    document.getElementById("refundAmount")?.addEventListener("input", () => {
        currentRefundEligibility = null;
        const submit = document.querySelector(".submit-refund-btn");
        const methodInfo = document.getElementById("refundMethodInfo");
        const bankDetails = document.getElementById("refundBankDetails");
        if (submit) submit.disabled = true;
        if (methodInfo) methodInfo.hidden = true;
        if (bankDetails) bankDetails.hidden = true;
        ["refundBankHolder", "refundBranchCode", "refundAccountNumber"].forEach((id) => {
            const input = document.getElementById(id);
            if (input) input.value = "";
        });
        const bankSelect = document.getElementById("refundBankName");
        if (bankSelect) bankSelect.value = "";
        const typeSelect = document.getElementById("refundAccountType");
        if (typeSelect) typeSelect.value = "";
        setRefundFeedback("Check PayFast refund options again after changing the amount.", "info");
    });
    const localDateKey = (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}-${String(date.getDate()).padStart(2, "0")}`;
    const johannesburgDateKey = (date) => {
        const parts = new Intl.DateTimeFormat("en-GB", {
            timeZone: "Africa/Johannesburg", year: "numeric", month: "2-digit", day: "2-digit"
        }).formatToParts(date);
        const values = Object.fromEntries(parts.map((part) => [part.type, part.value]));
        return `${values.year}-${values.month}-${values.day}`;
    };
    let reviewSlotRequestVersion = 0;
    const loadReviewSlots = async () => {
        const requestVersion = ++reviewSlotRequestVersion;
        const dateInput = document.getElementById("slotDate");
        const select = document.getElementById("slotSelect");
        const button = document.querySelector(".confirm-time-btn");
        const help = document.getElementById("slotHelp");
        if (!dateInput || !select) return;
        select.replaceChildren();
        const placeholder = document.createElement("option");
        placeholder.value = ""; placeholder.textContent = "Loading available times…"; select.appendChild(placeholder);
        if (button) button.disabled = true;
        if (help) help.textContent = "";
        select.setAttribute("aria-busy", "true");
        if (!dateInput.value) {
            select.replaceChildren(new Option("Choose a date first", ""));
            select.setAttribute("aria-busy", "false");
            return;
        }
        const result = await apiGet(`/staff/orders/slots?date=${encodeURIComponent(dateInput.value)}`);
        if (requestVersion !== reviewSlotRequestVersion) return;
        select.replaceChildren();
        select.setAttribute("aria-busy", "false");
        if (!result.success) {
            const failed = document.createElement("option"); failed.value = ""; failed.textContent = "Unable to load times"; select.appendChild(failed);
            if (help) help.textContent = result.error || "Unable to load available times.";
            return;
        }
        const slots = (Array.isArray(result.data) ? result.data : []).filter((slot) => slot.available);
        const choose = document.createElement("option"); choose.value = ""; choose.textContent = slots.length ? "Choose an available slot" : "No available slots for this date"; select.appendChild(choose);
        slots.forEach((slot) => {
            const option = document.createElement("option");
            // Preserve the exact local ISO format returned by the staff slot endpoint.
            option.value = JSON.stringify({ start: slot.start, end: slot.end });
            option.textContent = `${String(slot.start).slice(11, 16)} – ${String(slot.end).slice(11, 16)}`;
            select.appendChild(option);
        });
        if (help && !slots.length) help.textContent = "Choose another date to see available slots.";
        if (button) button.disabled = true;
    };
    const renderOrderItems = (items) => {
        const container = document.getElementById("modalItems");
        if (!container) return;
        container.replaceChildren();
        if (!Array.isArray(items) || !items.length) {
            const empty = document.createElement("p"); empty.textContent = "No item details were returned for this order."; container.appendChild(empty); return;
        }
        const canEditItems = currentReviewData?.order?.status === "submitted"
            && currentReviewData?.payment?.status === "tokenized";
        const promotion = currentReviewData?.promotion;
        const promoTargets = Array.isArray(promotion?.target_product_ids)
            ? promotion.target_product_ids.map(Number)
            : [];
        const isProductPromotion = promotion && promotion.discount_type !== "free_delivery";
        items.forEach((item) => {
            const row = document.createElement("div"); row.className = "order-item-line";
            row.dataset.productId = String(item.product_id || "");
            row.dataset.optionIds = JSON.stringify((item.customizations || []).map((option) => Number(option.id)).filter(Number.isInteger));
            let image;
            if (item.image_url) {
                image = document.createElement("img");
                image.className = "order-item-image";
                image.src = item.image_url;
                image.alt = item.product_name || item.name || "Menu item";
                image.loading = "lazy";
                image.addEventListener("error", () => {
                    const placeholder = document.createElement("div");
                    placeholder.className = "order-item-image order-item-image-placeholder";
                    placeholder.textContent = "Image unavailable";
                    image.replaceWith(placeholder);
                }, { once: true });
            } else {
                image = document.createElement("div");
                image.className = "order-item-image order-item-image-placeholder";
                image.textContent = "Image unavailable";
            }
            const details = document.createElement("div"); details.className = "order-item-details";
            const name = document.createElement("div"); name.className = "order-item-name";
            const title = document.createElement("strong"); title.textContent = item.product_name || item.name || `Menu item #${item.product_id || "?"}`; name.appendChild(title);
            if (Array.isArray(item.customizations) && item.customizations.length) {
                const extras = document.createElement("span");
                extras.className = "order-item-customizations";
                extras.textContent = `Extras: ${item.customizations.map((option) => option.name).join(", ")}`;
                name.appendChild(extras);
            }
            const freeQuantity = Math.max(0, Number(item.free_quantity || 0));
            const detail = document.createElement("span"); detail.textContent = `${Number(item.quantity || 0)} × ${money(item.unit_price ?? item.price)}${freeQuantity ? ` (${freeQuantity} free)` : ""}`; name.appendChild(detail);
            if (isProductPromotion && (promoTargets.length === 0 || promoTargets.includes(Number(item.product_id)))) {
                const promoBadge = document.createElement("span");
                promoBadge.className = "order-promo-eligible";
                promoBadge.textContent = "Promotion eligible";
                name.appendChild(promoBadge);
            }
            if (canEditItems) {
                const controls = document.createElement("div"); controls.className = "order-item-edit-controls";
                const quantity = document.createElement("input");
                const limits = currentReviewData?.limits || { max_item_quantity: 6, max_cart_items: 10 };
                const productQuantity = items.filter((other) => Number(other.product_id) === Number(item.product_id))
                    .reduce((sum, other) => sum + Number(other.quantity || 0), 0);
                const cartQuantity = items.reduce((sum, other) => sum + Number(other.quantity || 0), 0);
                const maxForRow = Math.max(Number(item.quantity || 1), Math.min(
                    Number(limits.max_item_quantity) - (productQuantity - Number(item.quantity || 0)),
                    Number(limits.max_cart_items) - (cartQuantity - Number(item.quantity || 0))
                ));
                quantity.type = "number"; quantity.min = "1"; quantity.max = String(Math.min(99, maxForRow)); quantity.step = "1";
                quantity.value = String(item.quantity || 1); quantity.setAttribute("aria-label", `Quantity for ${title.textContent}`);
                const remove = document.createElement("button"); remove.type = "button"; remove.dataset.removeOrderItem = "true"; remove.textContent = "Remove";
                controls.append(quantity, remove); name.appendChild(controls);
            }
            const total = document.createElement("strong"); total.textContent = money(item.line_total ?? (Number(item.quantity || 0) * Number(item.unit_price ?? item.price ?? 0)));
            details.appendChild(name);
            row.append(image, details, total); container.appendChild(row);
        });
    };

    const renderOrderPromotion = (promotion) => {
        const panel = document.getElementById("modalPromotionPanel");
        if (!panel) return;
        panel.hidden = !promotion;
        if (!promotion) return;

        const value = Number(promotion.discount_value || 0);
        const label = promotion.discount_type === "percentage" ? `${value}% off`
            : promotion.discount_type === "fixed_amount" ? `${money(value)} off`
                : promotion.discount_type === "buy_one_get_one" ? "Buy one, get one free per paid item"
                    : promotion.discount_type === "free_delivery" ? "Free delivery"
                        : "Promotion";
        setText("modalPromotionName", `${promotion.code || "Promotion"} - ${label}`);
        const targetNames = Array.isArray(promotion.target_product_names) ? promotion.target_product_names : [];
        const targetText = promotion.discount_type === "free_delivery"
            ? (targetNames.length ? `Free delivery offer for orders containing: ${targetNames.join(", ")}.` : "Free delivery offer for eligible delivery orders.")
            : (targetNames.length ? `Eligible menu items: ${targetNames.join(", ")}.` : "All menu items in the order are eligible.");
        setText("modalPromotionTargets", targetText);
    };

    const loadOrderEditProducts = async () => {
        const select = document.getElementById("addOrderItemSelect");
        if (!select) return;
        select.replaceChildren(new Option("Loading menu items…", ""));
        const result = await apiGet("/products");
        if (!result.success) {
            select.replaceChildren(new Option("Menu items unavailable", ""));
            return;
        }
        orderEditProducts = (Array.isArray(result.data) ? result.data : []).filter((product) =>
            product.is_available === true || Number(product.is_available) === 1
        );
        select.replaceChildren(new Option(orderEditProducts.length ? "Choose a menu item" : "No available menu items", ""));
        orderEditProducts.forEach((product) => {
            select.add(new Option(`${product.name} · ${money(product.price)}`, String(product.id)));
        });
    };
    const openOrderReview = async (id) => {
        currentReviewOrderId = id;
        currentReviewData = null;
        setText("modalOrderId", `Order #${id}`);
        setText("modalItems", "Loading order items…");
        renderOrderPromotion(null);
        openModal("#orderModal");
        const result = await apiGet(`/staff/orders/${id}`);
        if (!showResult(result)) return;
        const data = result.data || {};
        const order = data.order || data;
        currentReviewData = { ...data, order };
        const itemAdjustment = document.getElementById("orderItemAdjustment");
        const canEditItems = order.status === "submitted" && data.payment?.status === "tokenized";
        if (itemAdjustment) itemAdjustment.hidden = !canEditItems;
        if (canEditItems) await loadOrderEditProducts();
        const customer = data.customer || {};
        const address = data.address || {};
        setText("modalOrderId", `Order #${order.id || id}`);
        setText("modalCustomer", customer.full_name || customer.name || order.customer_name || "Customer");
        setText("modalContact", [customer.email, customer.phone].filter(Boolean).join(" · ") || "—");
        setText("modalPlaced", displayDateTime(order.created_at));
        setText("modalType", String(order.fulfilment_type || "—").replaceAll("_", " "));
        setText("modalTime", `${displayDateTime(order.confirmed_window_start || order.requested_window_start)}${order.confirmed_window_start ? " (confirmed)" : " (requested)"}`);
        const addressText = [address.address_line1, address.address_line2, address.suburb, address.city, address.postal_code].filter(Boolean).join(", ") || address.address || address.formatted_address || "No address supplied";
        const addressRow = document.getElementById("modalAddressRow");
        if (addressRow) addressRow.hidden = order.fulfilment_type !== "delivery";
        setText("modalAddress", addressText);
        renderOrderPromotion(data.promotion);
        renderOrderItems(data.items || order.items || []);
        const basketMode = order.pricing_mode === "basket_cost_recovery";
        const subtotalLabel = document.getElementById("modalSubtotal")?.closest(".order-total-row")?.querySelector("span");
        if (subtotalLabel) subtotalLabel.textContent = basketMode ? "Items after discounts" : "Subtotal";
        const serviceFee = Number(order.service_fee_amount || 0);
        const serviceFeeRow = document.getElementById("modalServiceFeeRow");
        if (serviceFeeRow) serviceFeeRow.hidden = !basketMode || serviceFee <= 0;
        setText("modalServiceFee", money(serviceFee));
        const discountRow = document.getElementById("modalDiscount")?.closest(".order-total-row");
        if (discountRow) discountRow.hidden = basketMode;
        setText("modalSubtotal", money(order.subtotal));
        setText("modalDiscount", money(order.locked_discount));
        setText("modalDeliveryFee", money(order.delivery_fee));
        setText("modalTotal", money(data.total ?? Math.max(0, Number(order.subtotal || 0) + serviceFee + Number(order.delivery_fee || 0)
            - (basketMode ? 0 : Number(order.locked_discount || 0) + Number(order.loyalty_points_redeemed || 0)
                - Number(order.loyalty_points_refunded || 0)))));
        setText("modalNotes", order.customer_notes || order.special_instructions || order.notes || "None");
        const refundSection = document.getElementById("refundSection");
        const payment = data.payment || {};
        const paymentStatus = String(payment.status || "").toLowerCase();
        const refundEligible = paymentStatus === "success" && Boolean(payment.gateway_reference)
            && !["cancelled", "declined"].includes(String(order.status || "").toLowerCase());
        if (refundSection) {
            refundSection.hidden = !refundEligible;
            refundSection.classList.toggle("show", refundEligible);
        }
        const refundAmount = document.getElementById("refundAmount");
        currentRefundEligibility = null;
        const refundInProgress = (data.refunds || []).some((refund) => ["pending", "submitted"].includes(refund.status));
        const refundPaidAmount = document.getElementById("refundPaidAmount");
        if (refundPaidAmount) refundPaidAmount.textContent = money(payment.amount);
        if (refundAmount) {
            const submitted = (data.refunds || []).filter((refund) => ["pending", "submitted", "completed"].includes(refund.status))
                .reduce((total, refund) => total + Number(refund.amount || 0), 0);
            refundAmount.max = Math.max(0, Number(payment.amount || 0) - submitted).toFixed(2);
            refundAmount.disabled = Number(refundAmount.max) <= 0 || refundInProgress;
            refundAmount.value = "";
        }
        const methodInfo = document.getElementById("refundMethodInfo");
        if (methodInfo) { methodInfo.hidden = true; methodInfo.textContent = ""; }
        const bankDetails = document.getElementById("refundBankDetails");
        if (bankDetails) bankDetails.hidden = true;
        ["refundBankHolder", "refundBranchCode", "refundAccountNumber"].forEach((id) => {
            const input = document.getElementById(id);
            if (input) input.value = "";
        });
        const bankSelect = document.getElementById("refundBankName");
        if (bankSelect) bankSelect.replaceChildren(new Option("Choose a bank", ""));
        const typeSelect = document.getElementById("refundAccountType");
        if (typeSelect) typeSelect.value = "";
        const refundReason = document.getElementById("refundReason");
        if (refundReason) { refundReason.value = ""; refundReason.disabled = refundInProgress; }
        const refundHistory = document.getElementById("refundHistory");
        const submitRefundButton = document.querySelector(".submit-refund-btn");
        if (submitRefundButton) submitRefundButton.disabled = true;
        const checkOptionsButton = document.querySelector(".check-refund-options-btn");
        if (checkOptionsButton) checkOptionsButton.disabled = refundInProgress || Number(refundAmount?.max || 0) <= 0;
        const checkRefundButton = document.querySelector(".check-refund-status-btn");
        if (checkRefundButton) checkRefundButton.hidden = !refundInProgress;
        if (checkRefundButton) checkRefundButton.disabled = false;
        setRefundFeedback(refundInProgress ? "A refund is awaiting PayFast confirmation. Check its status before requesting another refund." : "", "info");
        if (refundHistory) {
            refundHistory.replaceChildren();
            (data.refunds || []).forEach((refund) => {
                const entry = document.createElement("p");
                entry.className = `refund-history-entry refund-status-${String(refund.status || "pending").toLowerCase()}`;
                entry.textContent = `${money(refund.amount)} · ${refund.status} · ${refund.reason}`;
                refundHistory.appendChild(entry);
            });
        }
        const pending = order.status === "submitted";
        const confirmation = document.getElementById("confirmationSection");
        const status = document.getElementById("statusSection");
        if (confirmation) confirmation.hidden = !pending;
        if (status) status.classList.toggle("show", !pending && ["paid", "preparing", "ready"].includes(order.status));
        const statusSelect = document.getElementById("statusSelect");
        if (statusSelect) statusSelect.value = ({ paid: "preparing", preparing: "ready", ready: "completed" })[order.status] || "preparing";
        const dateInput = document.getElementById("slotDate");
        if (dateInput) {
            const requested = String(order.requested_window_start || "").slice(0, 10);
            const today = johannesburgDateKey(new Date());
            dateInput.min = today;
            dateInput.value = requested >= today ? requested : today;
        }
        const reason = document.getElementById("declineReason"); if (reason) reason.value = "";
        const slotSelect = document.getElementById("slotSelect"); if (slotSelect) slotSelect.replaceChildren();
        const slotButton = document.querySelector(".confirm-time-btn"); if (slotButton) slotButton.disabled = true;
        if (pending) await loadReviewSlots();
    };

    const loadCommissionSettings = async (container, nav) => {
        container.querySelector("#settings-commission")?.remove();
        nav?.querySelector('a[href="#settings-commission"]')?.remove();
        const card = document.createElement("section");
        card.className = "fbk-card";
        card.id = "settings-commission";
        const header = document.createElement("div");
        header.className = "card-h";
        const iconBox = document.createElement("span");
        iconBox.className = "ic";
        const icon = document.createElement("i");
        icon.className = "fa-solid fa-percent";
        icon.setAttribute("aria-hidden", "true");
        iconBox.appendChild(icon);
        const titleWrap = document.createElement("div");
        const title = document.createElement("h4");
        title.textContent = "Menu commission";
        const description = document.createElement("p");
        description.textContent = "Customer prices use the original item prices plus one server-calculated basket-level cost recovery. No separate transaction fee is added at checkout.";
        titleWrap.append(title, description);
        header.append(iconBox, titleWrap);
        card.appendChild(header);

        const configResult = await apiGet("/admin/commission/config");
        if (!configResult?.success) {
            const error = document.createElement("p");
            error.setAttribute("role", "alert");
            error.textContent = configResult?.error || "Commission configuration could not be loaded.";
            card.appendChild(error);
            container.appendChild(card);
            return false;
        }
        const config = configResult.data;
        const state = document.createElement("p");
        state.className = "commission-state";
        state.classList.add("commission-callout");
        state.textContent = `Hybrid menu pricing is ${config.enabled ? "enabled" : "disabled"}. ${config.enabled ? "Menu prices include the embedded commission; any remaining recovery is shown as a separate service fee before checkout." : "Customers currently see the original menu prices without recovery."}`;
        card.appendChild(state);
        const explanation = document.createElement("p");
        explanation.className = "commission-explanation";
        explanation.textContent = "Each menu item has one stable customer price: its original price plus the configured embedded commission. Paid add-ons remain unchanged. The backend calculates any remaining order-processing recovery as a separately disclosed service fee. Provider values are estimates until verified against merchant settlement; monthly overhead is excluded.";
        card.appendChild(explanation);

        const form = document.createElement("form");
        form.id = "commissionConfigForm";
        form.dataset.revision = String(config.revision);
        const grid = document.createElement("div");
        grid.className = "grid";
        const addField = (name, labelText, value, options = {}) => {
            const field = document.createElement("div");
            field.className = "fld";
            const id = `commission-${name}`;
            const label = document.createElement("label");
            label.htmlFor = id;
            label.textContent = labelText;
            const input = document.createElement("input");
            input.id = id;
            input.name = name;
            input.type = options.type || "number";
            input.value = String(value ?? "");
            input.required = true;
            if (input.type === "number") {
                input.step = options.step || "0.01";
                input.min = String(options.min ?? 0);
                if (options.max !== undefined) input.max = String(options.max);
            }
            const help = document.createElement("small");
            help.textContent = options.help || "";
            field.append(label, input, help);
            grid.appendChild(field);
            return input;
        };
        const revision = document.createElement("input");
        revision.type = "hidden";
        revision.name = "expected_revision";
        revision.value = String(config.revision);
        form.appendChild(revision);
        addField("reference_base_subtotal", "Reference basket subtotal (R)", config.reference_base_subtotal, {
            help: "Synthetic R97 launch reference from the financial investigation; not actual demand or an order average."
        });
        addField("embedded_menu_rate_percent", "Embedded menu component (%)", config.embedded_menu_rate_percent, {
            step: "0.01",
            max: 100,
            help: "Added to each base menu item price. Keep at or below the grossed-up PayFast percentage assumption."
        });
        addField("payfast_percent", "PayFast percentage assumption (%)", config.payfast_percent, {
            help: "Launch assumption only; actual fees vary by merchant method and settlement terms."
        });
        addField("payfast_fixed_fee", "PayFast fixed fee assumption (R)", config.payfast_fixed_fee, {
            help: "Applied only to a successful payment."
        });
        addField("whatsapp_per_order", "WhatsApp cost per submitted order (R)", config.whatsapp_per_order, {
            help: "Recorded as a separate estimate per submitted order."
        });
        addField("email_cost", "Email cost per order (R)", config.email_cost, {
            help: "Stored as a per-order estimate for operating-cost reporting."
        });
        addField("reason", "Reason for this configuration change", "", {
            type: "text",
            help: "Required for the admin audit history."
        });
        const enabledRow = document.createElement("label");
        enabledRow.className = "row";
        enabledRow.htmlFor = "commission-enabled";
        const enabledText = document.createElement("span");
        enabledText.className = "row-t";
        const enabledTitle = document.createElement("b");
        enabledTitle.textContent = "Enable hybrid menu and service-fee pricing";
        const enabledHelp = document.createElement("small");
        enabledHelp.textContent = "When disabled, customers pay original menu prices and no service fee is added.";
        enabledText.append(enabledTitle, enabledHelp);
        const enabledSwitch = document.createElement("span");
        enabledSwitch.className = "sw";
        const enabledInput = document.createElement("input");
        enabledInput.id = "commission-enabled";
        enabledInput.name = "enabled";
        enabledInput.type = "checkbox";
        enabledInput.checked = Boolean(config.enabled);
        enabledInput.setAttribute("aria-label", "Enable commission pricing");
        const switchTrack = document.createElement("i");
        enabledSwitch.append(enabledInput, switchTrack);
        enabledRow.append(enabledText, enabledSwitch);
        form.appendChild(enabledRow);
        const moneyForAdmin = (value) => `R${Number(value || 0).toFixed(2)}`;
        const calculated = document.createElement("p");
        calculated.className = "commission-rate";
        calculated.textContent = `Launch assumptions (not verified against settlement): PayFast ${config.payfast_percent}% plus ${moneyForAdmin(config.payfast_fixed_fee)} per successful payment; staff WhatsApp ${moneyForAdmin(config.whatsapp_per_order)} per submitted order; customer email ${moneyForAdmin(config.email_cost)}. ${config.source_label === "launch_assumption" ? "These are launch estimates." : "Source: " + (config.source_label || "admin configuration") + "."}`;
        const save = document.createElement("button");
        save.type = "submit";
        save.className = "ghost";
        save.textContent = "Save commission settings";
        form.append(grid, calculated, save);
        card.appendChild(form);

        const examplesHeading = document.createElement("h5");
        examplesHeading.textContent = "Menu price and service-fee examples";
        card.appendChild(examplesHeading);
        const examples = document.createElement("ul");
        examples.className = "commission-example-list";
        const exampleRows = (config.hybrid_pricing_examples || []).map((example) => ({
            base: example.base_subtotal,
            menu: example.menu_subtotal,
            service: example.service_fee,
            customer: example.customer_total
        }));
        exampleRows.forEach((example) => {
            const item = document.createElement("li");
            item.className = "commission-example";
            item.textContent = `Base R${example.base} → menu items R${example.menu} + service fee R${example.service} = R${example.customer}`;
            examples.appendChild(item);
        });
        card.appendChild(examples);

        const historyHeading = document.createElement("h5");
        historyHeading.textContent = "Recent configuration history";
        card.appendChild(historyHeading);
        const historyResult = await apiGet("/admin/commission/history");
        const historyList = document.createElement("ul");
        historyList.className = "commission-history-list";
        if (historyResult?.success && Array.isArray(historyResult.data)) {
            historyResult.data.forEach((entry) => {
                const item = document.createElement("li");
                item.className = "commission-history-item";
                item.textContent = `Revision ${entry.revision} · ${entry.admin_name || "Former admin"} · ${entry.reason} · ${entry.created_at}`;
                historyList.appendChild(item);
            });
            if (!historyResult.data.length) {
                const empty = document.createElement("li");
                empty.textContent = "No configuration changes have been recorded.";
                historyList.appendChild(empty);
            }
        } else {
            const error = document.createElement("li");
            error.textContent = historyResult?.error || "Configuration history could not be loaded.";
            historyList.appendChild(error);
        }
        card.appendChild(historyList);
        container.appendChild(card);
        if (nav) {
            const link = document.createElement("a");
            link.href = "#settings-commission";
            const navIcon = document.createElement("i");
            navIcon.className = "fa-solid fa-percent";
            navIcon.setAttribute("aria-hidden", "true");
            link.append(navIcon, document.createTextNode("Menu commission"));
            nav.appendChild(link);
        }

        const financialsHeading = document.createElement("h5");
        financialsHeading.textContent = "Commission and operating-cost records";
        card.appendChild(financialsHeading);
        const financialsResult = await apiGet("/admin/commission/financials");
        if (!financialsResult?.success) {
            const error = document.createElement("p");
            error.setAttribute("role", "alert");
            error.textContent = financialsResult?.error || "Commission financial records could not be loaded.";
            card.appendChild(error);
        } else {
            const financials = financialsResult.data;
            const money = (value) => `R${Number(value || 0).toFixed(2)}`;
            const summary = document.createElement("p");
            summary.textContent = `${financials.paid_orders} paid orders · Customer order value ${money(financials.customer_order_value)} · Restaurant base-price value ${money(financials.restaurant_base_value)} · Gross recovery / commission ${money(financials.commission_gross)} · Service fees collected ${money(financials.service_fees_collected)}`;
            card.appendChild(summary);
            const costs = document.createElement("p");
            costs.textContent = `PayFast fees reported: ${money(financials.payfast_fees_reported)} · Fee estimates: ${money(financials.payfast_fees_estimated)} · WhatsApp cost estimate: ${money(financials.whatsapp_cost_estimate)} · Email cost estimate: ${money(financials.email_cost_estimate)}`;
            card.append(costs, document.createTextNode(financials.profit_note || ""));
            if (financials.estimated_net_transaction_contribution) {
                const netContribution = document.createElement("p");
                netContribution.textContent = `Estimated gross transaction contribution after reported/estimated PayFast fees and submitted-order WhatsApp/email assumptions: ${money(financials.estimated_net_transaction_contribution)}. This excludes monthly overhead and is not verified profit.`;
                card.appendChild(netContribution);
            }
            if (financials.monthly_overhead_assumption) {
                const overhead = document.createElement("p");
                overhead.textContent = `Monthly overhead assumption: ${money(financials.monthly_overhead_assumption)} · Paid orders this month: ${financials.paid_orders_this_month || 0} · Indicative overhead recovery per paid order: ${money(financials.monthly_overhead_recovery_per_order)}. This is reporting only and is not included in customer prices.`;
                card.appendChild(overhead);
            }
            const byItemHeading = document.createElement("h6");
            byItemHeading.textContent = "Paid-order commission by menu item";
            card.appendChild(byItemHeading);
            const itemList = document.createElement("ul");
            (financials.commission_by_item || []).forEach((entry) => {
                const item = document.createElement("li");
                const hybridPricing = entry.pricing_algorithm_version === "menu-commission-service-fee-v1";
                const recoveryLabel = hybridPricing
                    ? "embedded commission"
                    : entry.pricing_mode === "basket_cost_recovery" ? "allocated recovery" : "gross commission";
                const rateLabel = hybridPricing
                    ? `${Number(entry.commission_rate_bps) / 100}% embedded`
                    : entry.pricing_mode === "basket_cost_recovery" ? "basket mode" : `${Number(entry.commission_rate_bps) / 100}%`;
                item.textContent = `${entry.product_name} · ${rateLabel} · base ${money(entry.restaurant_base_value)} · ${recoveryLabel} ${money(entry.commission_gross)}`;
                itemList.appendChild(item);
            });
            if (!itemList.childElementCount) {
                const empty = document.createElement("li");
                empty.textContent = "No paid commission orders have been recorded.";
                itemList.appendChild(empty);
            }
            card.appendChild(itemList);
            const orderHeading = document.createElement("h6");
            orderHeading.textContent = "Commission snapshots by order";
            card.appendChild(orderHeading);
            const orderList = document.createElement("ul");
            (financials.recent_orders || []).forEach((entry) => {
                const item = document.createElement("li");
                const rate = Number(entry.commission_rate_bps || 0) / 100;
                const payfastCost = entry.payfast_fee_reported ?? entry.payfast_fee_estimate;
                const pricingLabel = entry.pricing_algorithm_version === "menu-commission-service-fee-v1"
                    ? `${rate}% embedded + service fee ${money(entry.service_fee_amount)}`
                    : entry.pricing_mode === "basket_cost_recovery" ? "basket recovery" : `${rate}% item commission`;
                item.textContent = `Order #${entry.id} · ${entry.payment_status || "unpaid"} · ${pricingLabel} · base ${money(entry.base_subtotal)} · gross recovery / commission ${money(entry.commission_gross_amount)} · customer total ${money(entry.customer_order_value)} · PayFast cost ${money(payfastCost)} · WhatsApp ${money(entry.commission_whatsapp_cost_estimate)} · Email ${money(entry.commission_email_cost_estimate)}`;
                orderList.appendChild(item);
            });
            if (!orderList.childElementCount) {
                const empty = document.createElement("li");
                empty.textContent = "No commission-bearing orders have been recorded.";
                orderList.appendChild(empty);
            }
            card.appendChild(orderList);
        }
        return true;
    };

    const loadSettings = async () => {
        const result = await apiGet("/admin/settings");
        if (!showResult(result)) return false;
        const content = document.querySelector(".dashboard-content");
        if (!content) return false;
        content.replaceChildren();
        const form = document.createElement("form");
        form.id = "adminApiSettingsForm";
        form.className = "fbk-settings-form";
        const settings = result.data;
        const nav = document.getElementById("fbkNav");
        const sectionDefinitions = [
            ["business", "fa-store", "Business contact", "Public address and phone customers use to reach the store."],
            ["trading", "fa-clock", "Trading hours", "Choose which days you trade and set each day’s opening window."],
            ["orders", "fa-bag-shopping", "Order handling", "Control order acceptance, minimums, slot capacity, and cart limits."],
            ["security", "fa-shield-halved", "Admin security", "Add an email verification step to administrator sign-in."]
        ];
        nav?.replaceChildren();
        const sections = {};
        sectionDefinitions.forEach(([id, icon, titleText, descriptionText], index) => {
            const section = document.createElement("section");
            section.className = "fbk-card";
            section.id = `settings-${id}`;
            const header = document.createElement("div");
            header.className = "card-h";
            const iconBox = document.createElement("span");
            iconBox.className = "ic";
            const iconNode = document.createElement("i");
            iconNode.className = `fa-solid ${icon}`;
            iconNode.setAttribute("aria-hidden", "true");
            const heading = document.createElement("div");
            const title = document.createElement("h4");
            title.textContent = titleText;
            const description = document.createElement("p");
            description.textContent = descriptionText;
            iconBox.appendChild(iconNode);
            heading.append(title, description);
            header.append(iconBox, heading);
            section.appendChild(header);
            sections[id] = section;
            form.appendChild(section);

            if (nav) {
                const link = document.createElement("a");
                link.href = `#${section.id}`;
                if (index === 0) link.classList.add("on");
                const navIcon = document.createElement("i");
                navIcon.className = `fa-solid ${icon}`;
                navIcon.setAttribute("aria-hidden", "true");
                link.append(navIcon, document.createTextNode(titleText));
                nav.appendChild(link);
            }
        });

        const addField = (sectionId, name, labelText, options = {}) => {
            const field = document.createElement("div");
            field.className = `fld${options.wide ? " wide" : ""}`;
            const id = `setting-${name}`;
            const label = document.createElement("label");
            label.htmlFor = id;
            label.textContent = labelText;
            const input = document.createElement("input");
            input.id = id;
            input.name = name;
            input.type = options.type || "number";
            input.required = true;
            if (options.step) input.step = options.step;
            if (options.min !== undefined) input.min = String(options.min);
            if (options.max !== undefined) input.max = String(options.max);
            if (options.maxLength) input.maxLength = options.maxLength;
            if (options.autocomplete) input.autocomplete = options.autocomplete;
            input.value = String(settings[name] ?? "");
            const inputWrap = document.createElement("div");
            inputWrap.className = "inp";
            inputWrap.appendChild(input);
            if (options.unit) {
                const unit = document.createElement("em");
                unit.textContent = options.unit;
                inputWrap.appendChild(unit);
            }
            field.append(label, inputWrap);
            if (options.help) {
                const help = document.createElement("small");
                help.textContent = options.help;
                field.appendChild(help);
            }
            sections[sectionId].appendChild(field);
            return input;
        };
        const addToggle = (sectionId, name, labelText, helpText) => {
            const row = document.createElement("label");
            row.className = "row";
            const text = document.createElement("span");
            text.className = "row-t";
            const title = document.createElement("b");
            title.textContent = labelText;
            const help = document.createElement("small");
            help.textContent = helpText;
            text.append(title, help);
            const switchWrap = document.createElement("span");
            switchWrap.className = "sw";
            const input = document.createElement("input");
            input.type = "checkbox";
            input.name = name;
            input.checked = Boolean(Number(settings[name]));
            input.setAttribute("aria-label", labelText);
            const track = document.createElement("i");
            switchWrap.append(input, track);
            row.append(text, switchWrap);
            sections[sectionId].appendChild(row);
        };
        const addGrid = (sectionId, fields) => {
            const grid = document.createElement("div");
            grid.className = "grid";
            sections[sectionId].appendChild(grid);
            fields.forEach(([name, label, options]) => {
                addField(sectionId, name, label, options);
                grid.appendChild(sections[sectionId].lastElementChild);
            });
        };

        addGrid("business", [
            ["business_phone", "Customer contact phone / WhatsApp", { type: "tel", maxLength: 30, autocomplete: "tel", help: "Shown on the customer home page." }],
            ["business_address", "Public business address", { type: "text", maxLength: 255, autocomplete: "street-address", help: "Shown in the customer contact section." }]
        ]);

        const schedule = Array.isArray(settings.trading_hours) ? settings.trading_hours : [];
        const hoursByDay = new Map(schedule.map((hours) => [Number(hours.weekday), hours]));
        const days = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"];
        const hoursRoot = document.createElement("div");
        hoursRoot.className = "hours";
        sections.trading.appendChild(hoursRoot);
        days.forEach((dayName, index) => {
            const weekday = index + 1;
            const day = hoursByDay.get(weekday) || { is_open: weekday < 7, open_time: "11:00", close_time: "18:00" };
            const row = document.createElement("div");
            row.className = `hr${day.is_open ? "" : " off"}`;
            const dayLabel = document.createElement("b");
            dayLabel.textContent = dayName;
            const times = document.createElement("div");
            times.className = "tm";
            const open = document.createElement("input");
            open.type = "time";
            open.value = String(day.open_time || "11:00").slice(0, 5);
            open.dataset.weekday = String(weekday);
            open.dataset.hourField = "open_time";
            open.disabled = !day.is_open;
            open.required = Boolean(day.is_open);
            open.setAttribute("aria-label", `${dayName} opening time`);
            const to = document.createElement("span");
            to.textContent = "to";
            const close = document.createElement("input");
            close.type = "time";
            close.value = String(day.close_time || "18:00").slice(0, 5);
            close.dataset.weekday = String(weekday);
            close.dataset.hourField = "close_time";
            close.disabled = !day.is_open;
            close.required = Boolean(day.is_open);
            close.setAttribute("aria-label", `${dayName} closing time`);
            times.append(open, to, close);
            const closed = document.createElement("span");
            closed.className = "cl";
            closed.textContent = "Closed";
            const switchWrap = document.createElement("span");
            switchWrap.className = "sw";
            const toggle = document.createElement("input");
            toggle.type = "checkbox";
            toggle.checked = Boolean(day.is_open);
            toggle.dataset.openWeekday = String(weekday);
            toggle.setAttribute("aria-label", `${dayName} open for ordering`);
            const track = document.createElement("i");
            switchWrap.append(toggle, track);
            toggle.addEventListener("change", () => {
                row.classList.toggle("off", !toggle.checked);
                open.disabled = close.disabled = !toggle.checked;
                open.required = close.required = toggle.checked;
            });
            row.append(dayLabel, times, closed, switchWrap);
            hoursRoot.appendChild(row);
        });

        addGrid("orders", [
            ["minimum_order_amount", "Minimum order amount", { min: 0, max: 100000, step: "0.01", unit: "R", help: "Measured against the item subtotal before promo-code discounts." }],
            ["slot_duration_minutes", "Slot length", { min: 5, max: 240, step: "1", unit: "min" }],
            ["max_orders_per_slot", "Maximum orders per time slot", { min: 1, max: 4294967295, step: "1", unit: "orders" }],
            ["max_advance_booking_days", "Maximum days ahead customers can book", { min: 1, max: 365, step: "1", unit: "days" }],
            ["max_item_quantity", "Maximum quantity of one menu item", { min: 1, max: 99, step: "1", unit: "items" }],
            ["max_cart_items", "Maximum cart quantity, including item quantities", { min: 1, max: 500, step: "1", unit: "items" }]
        ]);

        addToggle("security", "admin_email_2fa_enabled", "Require email code for admin login", "When enabled, administrators must enter a one-time code sent to their account email after entering their password. This setting is off by default.");
        addToggle("orders", "enforce_minimum_order", "Enforce minimum order amount", "When enabled, customers must meet the amount above before placing an order. Turn this off to show it as guidance only.");
        addToggle("orders", "ordering_enabled", "Accept new collection orders", "Pause checkout for new collection orders.");

        const getCurrentState = () => {
            const state = {};
            new FormData(form).forEach((value, key) => { state[key] = value; });
            ["ordering_enabled", "enforce_minimum_order", "admin_email_2fa_enabled"].forEach((key) => {
                state[key] = Boolean(form.elements.namedItem(key).checked);
            });
            state.trading_hours = [...form.querySelectorAll(".hr")].map((row, index) => ({
                weekday: index + 1,
                is_open: row.querySelector("[data-open-weekday]").checked,
                open_time: row.querySelector('[data-hour-field="open_time"]').value,
                close_time: row.querySelector('[data-hour-field="close_time"]').value
            }));
            return JSON.stringify(state);
        };
        const originalState = getCurrentState();
        const saveBar = document.getElementById("saveBar");
        const updateDirtyState = () => saveBar?.classList.toggle("show", getCurrentState() !== originalState);
        form.addEventListener("input", updateDirtyState);
        form.addEventListener("change", updateDirtyState);
        form.querySelectorAll(".hr [data-open-weekday]").forEach((toggle) => {
            toggle.addEventListener("change", updateDirtyState);
        });
        content.appendChild(form);
        await loadCommissionSettings(content, nav);
        saveBar?.classList.remove("show");
        updateSettingsActionState();
        return true;
    };

    saveSettingsButton?.addEventListener("click", () => {
        if (settingsActionInFlight) return;
        document.getElementById("adminApiSettingsForm")?.requestSubmit();
    });
    discardSettingsButton?.addEventListener("click", async () => {
        if (settingsActionInFlight || !document.getElementById("adminApiSettingsForm")) return;
        settingsActionInFlight = true;
        settingsAction = "discarding";
        updateSettingsActionState();
        try {
            if (await loadSettings()) {
                const toast = document.getElementById("toast");
                if (toast) {
                    toast.querySelector("span").textContent = "Changes discarded";
                    toast.classList.add("show");
                    window.setTimeout(() => toast.classList.remove("show"), 2500);
                }
            }
        } finally {
            settingsActionInFlight = false;
            settingsAction = null;
            updateSettingsActionState();
        }
    });

    const pageLoaders = {
        "dashboard.html": loadDashboard,
        "reports.html": loadReports,
        "categories.html": loadCategories,
        "menu-items.html": loadProducts,
        "promotions.html": loadPromotions,
        "staff-users.html": loadStaff,
        "customers.html": loadCustomers,
        "support-tickets.html": loadSupportTickets,
        "orders.html": loadOrders,
        "settings.html": loadSettings
    };

    const closeModal = (selector) => document.querySelector(selector)?.classList.remove("show");
    const openModal = (selector) => document.querySelector(selector)?.classList.add("show");
    let editingId = null;

    
    document.addEventListener("click", (event) => {
        const button = event.target.closest("[data-quick-action]");
        if (!button) return;

        event.preventDefault();

        const pages = {
            menu: "menu-items.html",
            promotion: "promotions.html",
            orders: "orders.html",
            reports: "reports.html"
        };

        const page = pages[button.dataset.quickAction];
        if (page) {
            window.location.href = page;
        }
    });

    
    document.addEventListener("click", async (event) => {
        const target = event.target.closest("[data-admin-action], #addCategoryBtn, #addMenuBtn, #addItemOptionBtn, [data-remove-item-option], #addPromotionBtn, #addUserBtn, #updateReportBtn, #printReportBtn, #saveHoursBtn, #saveAccountBtn, #addOrderItemBtn, #saveOrderAdjustmentsBtn, [data-remove-order-item], .close-category-modal, .close-menu-modal, #closePromotionModal, #closeUserModal, #cancelUserBtn, .close-modal, .refresh-btn, .accept-order-btn, .confirm-time-btn, .confirm-decline-btn, .save-status-btn, .submit-refund-btn, .check-refund-status-btn, .check-refund-options-btn");
        if (!target) return;
        const action = target.dataset.adminAction;
        if (!action && !target.matches("#addCategoryBtn, #addMenuBtn, #addItemOptionBtn, [data-remove-item-option], #addPromotionBtn, #addUserBtn, #updateReportBtn, #printReportBtn, #saveHoursBtn, #saveAccountBtn, #addOrderItemBtn, #saveOrderAdjustmentsBtn, [data-remove-order-item], .close-category-modal, .close-menu-modal, #closePromotionModal, #closeUserModal, #cancelUserBtn, .close-modal, .refresh-btn, .accept-order-btn, .confirm-time-btn, .confirm-decline-btn, .save-status-btn, .submit-refund-btn, .check-refund-status-btn, .check-refund-options-btn")) return;
        event.preventDefault(); event.stopImmediatePropagation();

        if (action === "support-ticket-open") return openSupportTicket(target.dataset.id);

        if (target.matches(".close-category-modal")) return closeModal("#categoryModal");
        if (target.matches(".close-menu-modal")) return closeModal("#menuModal");
        if (target.matches("#closePromotionModal")) return closeModal("#promotionModal");
        if (target.matches("#closeUserModal, #cancelUserBtn")) return closeModal("#userModal");
        if (target.matches(".close-modal")) return closeModal(target.closest("#orderModal") ? "#orderModal" : "#customerModal");
        if (target.matches("[data-remove-order-item]")) {
            target.closest(".order-item-line")?.remove();
            return;
        }
        if (target.matches("#addItemOptionBtn")) {
            document.getElementById("itemOptions")?.appendChild(createProductOptionRow());
            return;
        }
        if (target.matches("[data-remove-item-option]")) {
            const list = document.getElementById("itemOptions");
            target.closest(".optional-extra-row")?.remove();
            if (list && !list.children.length) list.appendChild(createProductOptionRow());
            return;
        }
        if (target.matches("#addOrderItemBtn")) {
            const productId = Number(document.getElementById("addOrderItemSelect")?.value);
            const product = orderEditProducts.find((item) => Number(item.id) === productId);
            if (!product || !Array.isArray(currentReviewData?.items)) return alert("Choose an available menu item first.");
            const existing = currentReviewData.items.find((item) => Number(item.product_id) === productId
                && (!Array.isArray(item.customizations) || item.customizations.length === 0));
            const limits = currentReviewData.limits || { max_item_quantity: 6, max_cart_items: 10 };
            const productTotal = currentReviewData.items
                .filter((item) => Number(item.product_id) === productId)
                .reduce((sum, item) => sum + Number(item.quantity || 0), 0);
            const cartTotal = currentReviewData.items.reduce((sum, item) => sum + Number(item.quantity || 0), 0);
            if (productTotal >= Number(limits.max_item_quantity) || cartTotal >= Number(limits.max_cart_items)) {
                return alert(`Current settings allow up to ${limits.max_item_quantity} of one menu item and ${limits.max_cart_items} total items. Reduce the order before adding another.`);
            }
            if (existing) {
                if (Number(existing.quantity) >= 99) return alert("An item quantity cannot exceed 99.");
                existing.quantity = Number(existing.quantity) + 1;
            } else {
                currentReviewData.items.push({ product_id: productId, product_name: product.name, quantity: 1, unit_price: Number(product.price), image_url: product.image_url || null });
            }
            renderOrderItems(currentReviewData.items);
            return;
        }
        if (target.matches("#saveOrderAdjustmentsBtn") && currentReviewOrderId) {
            const rows = [...(document.getElementById("modalItems")?.querySelectorAll(".order-item-line") || [])];
            const adjustedItems = [];
            for (const row of rows) {
                const productId = Number(row.dataset.productId);
                const quantity = Number(row.querySelector('input[type="number"]')?.value);
                if (!Number.isInteger(productId) || productId < 1 || !Number.isInteger(quantity) || quantity < 1 || quantity > 99) {
                    return alert("Each item needs a whole-number quantity between 1 and 99.");
                }
                let optionIds = [];
                try { optionIds = JSON.parse(row.dataset.optionIds || "[]"); } catch (_) {}
                adjustedItems.push({ product_id: productId, quantity, option_ids: optionIds });
            }
            if (!adjustedItems.length) return alert("An order must contain at least one menu item.");
            if (!confirm(`Save these item changes and charge the updated total for order #${currentReviewOrderId}?`)) return;
            const orderId = currentReviewOrderId;
            target.disabled = true;
            const result = await apiPost(`/staff/orders/${orderId}/adjust`, { adjusted_items: adjustedItems });
            target.disabled = false;
            if (!showResult(result)) {
                await loadOrders();
                await openOrderReview(orderId);
                return;
            }
            await loadOrders();
            await openOrderReview(orderId);
            return;
        }
        if (target.matches("#updateReportBtn")) return loadReports();
        if (target.matches("#printReportBtn")) return window.print();
        if (target.matches("#saveHoursBtn, #saveAccountBtn")) {
            const form = document.getElementById("adminApiSettingsForm");
            if (form) return form.requestSubmit();
            return alert("Settings form is not available.");
        }
        if (target.matches("#addCategoryBtn")) { editingId = null; document.getElementById("categoryForm")?.reset(); openModal("#categoryModal"); return; }
        if (target.matches("#addMenuBtn")) { editingId = null; document.getElementById("menuForm")?.reset(); setProductOptionRows(); openModal("#menuModal"); return; }
        if (target.matches("#addPromotionBtn")) {
            editingId = null;
            document.getElementById("promotionForm")?.reset();
            const products = document.getElementById("promotionProducts");
            if (products) [...products.options].forEach((option) => { option.selected = false; });
            updatePromotionValueUI();
            openModal("#promotionModal");
            return;
        }
        if (target.matches("#addUserBtn")) { editingId = null; document.getElementById("userForm")?.reset(); openModal("#userModal"); return; }

        const id = Number(target.dataset.id);
        const record = (action || "").startsWith("product-") ? window.adminProducts?.find((item) => Number(item.id) === id)
            : (action || "").startsWith("category-") ? null
            : (action || "").startsWith("promotion-") ? window.adminPromotions?.find((item) => Number(item.id) === id)
            : (action || "").startsWith("staff-") ? window.adminStaff?.find((item) => Number(item.id) === id)
            : (action || "").startsWith("customer-") ? window.adminCustomers?.find((item) => Number(item.id) === id)
            : (action || "").startsWith("order-") ? window.adminOrders?.find((item) => Number(item.id) === id) : null;

        if (action === "product-toggle" && record) {
            const result = await apiPut(`/staff/products/${id}/availability`, { is_available: !record.is_available });
            if (showResult(result)) await loadProducts();
        } else if (role === "admin" && action === "product-delete" && confirm("Remove this menu item?")) {
            const result = await apiDelete(`/admin/products/${id}`); if (showResult(result)) await loadProducts();
        } else if (role === "admin" && action === "product-edit" && record) {
            editingId = id;
            document.getElementById("itemName").value = record.name;
            document.getElementById("itemCategory").value = record.category_id;
            document.getElementById("itemPrice").value = record.base_price;
            document.getElementById("itemImage").value = record.image_key || "";
            document.getElementById("itemDescription").value = record.description || "";
            setProductOptionRows(record.options || []);
            openModal("#menuModal");
        } else if (action === "category-delete" && confirm("Delete this category? It must have no products assigned.")) {
            const result = await apiDelete(`/admin/categories/${id}`); if (showResult(result)) await loadCategories();
        } else if (action === "category-edit") {
            const result = await apiGet("/admin/categories");
            const category = result.data?.find((item) => Number(item.id) === id);
            if (!category) return showResult(result);
            editingId = id;
            document.getElementById("categoryName").value = category.name;
            document.getElementById("categoryDescription").value = category.description || "";
            openModal("#categoryModal");
        } else if (action === "promotion-toggle" && record) {
            const result = await apiPut(`/admin/promotions/${id}`, { is_active: !Boolean(Number(record.is_active)) });
            if (showResult(result)) await loadPromotions();
        } else if (action === "promotion-edit" && record) {
            editingId = id;
            document.getElementById("promotionName").value = record.code;
            document.getElementById("promotionDiscount").value = record.discount_value;
            document.getElementById("promotionType").value = record.discount_type;
            document.getElementById("promotionStartDate").value = record.start_date || "";
            document.getElementById("promotionEndDate").value = record.end_date || "";
            document.getElementById("promotionStatus").value = record.is_active ? "active" : "inactive";
            const products = document.getElementById("promotionProducts");
            if (products) {
                const targets = new Set((record.target_product_ids || []).map(Number));
                [...products.options].forEach((option) => { option.selected = targets.has(Number(option.value)); });
            }
            updatePromotionValueUI();
            openModal("#promotionModal");
        } else if ((action === "staff-toggle" || action === "staff-edit") && record) {
            if (action === "staff-toggle") {
                const result = await apiPut(`/admin/staff/${id}`, { is_active: !Boolean(Number(record.is_active)) });
                if (showResult(result)) await loadStaff();
            } else {
                editingId = id;
                document.getElementById("userName").value = record.full_name;
                document.getElementById("userEmail").value = record.email;
                document.getElementById("userRole").value = record.role;
                openModal("#userModal");
            }
        } else if (action === "customer-toggle" && record) {
            const result = await apiPut(`/admin/customers/${id}`, { is_active: !Boolean(Number(record.is_active)) });
            if (showResult(result)) await loadCustomers();
        } else if (action === "customer-view" && record) {
            document.getElementById("detailName").textContent = record.full_name;
            document.getElementById("detailCustomerId").textContent = `Customer #${record.id}`;
            document.getElementById("detailEmail").textContent = record.email;
            document.getElementById("detailPhone").textContent = record.phone || "—";
            document.getElementById("detailOrders").textContent = record.order_count;
            document.getElementById("detailSpent").textContent = "R" + Number(record.total_spent).toFixed(2);
            openModal("#customerModal");
        } else if (action === "order-review" && record) {
            await openOrderReview(id);
        } else if (target.matches(".accept-order-btn") && currentReviewOrderId) {
            const order = currentReviewData?.order;
            if (!order || order.status !== "submitted") return;
            target.disabled = true;
            const result = await apiPost(`/staff/orders/${currentReviewOrderId}/confirm`, {});
            target.disabled = false;
            if (showResult(result)) { closeModal("#orderModal"); await loadOrders(); }
        } else if (target.matches(".confirm-time-btn") && currentReviewOrderId) {
            const select = document.getElementById("slotSelect");
            if (!select?.value) return alert("Choose an available slot first.");
            let selected;
            try {
                selected = JSON.parse(select.value);
            } catch {
                return alert("Choose a valid available time slot.");
            }
            if (!selected?.start || !selected?.end) return alert("Choose a valid available time slot.");
            target.disabled = true;
            const result = await apiPost(`/staff/orders/${currentReviewOrderId}/confirm`, {
                confirmed_window_start: selected.start,
                confirmed_window_end: selected.end
            });
            target.disabled = false;
            if (showResult(result)) { closeModal("#orderModal"); await loadOrders(); }
        } else if (target.matches(".confirm-decline-btn") && currentReviewOrderId) {
            const reason = document.getElementById("declineReason")?.value.trim() || "";
            if (!reason) return alert("Please enter a reason for declining this order.");
            if (reason.length > 255) return alert("The decline reason must be 255 characters or fewer.");
            target.disabled = true;
            const result = await apiPost(`/staff/orders/${currentReviewOrderId}/decline`, { reason });
            target.disabled = false;
            if (showResult(result)) { closeModal("#orderModal"); await loadOrders(); }
        } else if (target.matches(".check-refund-options-btn") && currentReviewOrderId) {
            const amount = Number(document.getElementById("refundAmount")?.value);
            if (!Number.isFinite(amount) || amount <= 0) return setRefundFeedback("Enter a positive refund amount first.", "error");
            target.disabled = true;
            setRefundFeedback("Checking the available refund method with PayFast…", "info");
            const result = await apiPost(`/staff/orders/${currentReviewOrderId}/refund-eligibility`, { amount });
            target.disabled = false;
            if (!result?.success || !result.data) {
                const error = result?.error || "PayFast could not check the refund options.";
                setRefundFeedback(error, "error");
                return;
            }
            const options = result.data;
            currentRefundEligibility = { amount: Number(amount.toFixed(2)), ...options };
            const methodInfo = document.getElementById("refundMethodInfo");
            const bankDetails = document.getElementById("refundBankDetails");
            const submit = document.querySelector(".submit-refund-btn");
            const method = String(options.method || "");
            if (method === "BANK_PAYOUT") {
                const bankSelect = document.getElementById("refundBankName");
                const banks = Array.isArray(options.bank_names) ? options.bank_names : [];
                if (bankSelect) {
                    bankSelect.replaceChildren(new Option("Choose a bank", ""));
                    banks.forEach((bank) => {
                        const value = typeof bank === "string" ? bank : (bank.bank_name || bank.value || bank.code || "");
                        const label = typeof bank === "string" ? bank : (bank.label || bank.name || value);
                        if (value) bankSelect.add(new Option(label, value));
                    });
                }
                if (methodInfo) {
                    methodInfo.textContent = banks.length ? "PayFast requires a bank payout for this amount. Enter the customer’s payout details below." : "PayFast requires a bank payout, but did not return an eligible bank list. Refresh the options or handle the payout in PayFast.";
                    methodInfo.hidden = false;
                }
                if (bankDetails) bankDetails.hidden = banks.length === 0;
                if (submit) submit.disabled = banks.length === 0;
                setRefundFeedback(banks.length ? "PayFast supports this refund as a bank payout." : "No eligible bank list was returned by PayFast, so this refund cannot be submitted here.", banks.length ? "success" : "error");
            } else if (method === "PAYMENT_SOURCE") {
                if (methodInfo) { methodInfo.textContent = "PayFast will return this refund to the original payment method."; methodInfo.hidden = false; }
                if (bankDetails) bankDetails.hidden = true;
                ["refundBankHolder", "refundBranchCode", "refundAccountNumber", "refundBankName", "refundAccountType"].forEach((id) => {
                    const input = document.getElementById(id);
                    if (input) input.value = "";
                });
                if (submit) submit.disabled = false;
                setRefundFeedback("PayFast supports a refund to the original payment method.", "success");
            } else {
                currentRefundEligibility = null;
                if (methodInfo) { methodInfo.textContent = "PayFast does not offer an automated refund method for this amount."; methodInfo.hidden = false; }
                if (bankDetails) bankDetails.hidden = true;
                if (submit) submit.disabled = true;
                setRefundFeedback("PayFast does not offer an automated refund method for this amount.", "error");
            }
        } else if (target.matches(".submit-refund-btn") && currentReviewOrderId) {
            const amount = Number(document.getElementById("refundAmount")?.value);
            const reason = document.getElementById("refundReason")?.value.trim() || "";
            if (!Number.isFinite(amount) || amount <= 0 || reason.length < 3 || reason.length > 255) {
                return setRefundFeedback("Enter a positive refund amount and a reason between 3 and 255 characters.", "error");
            }
            if (!currentRefundEligibility || currentRefundEligibility.amount !== Number(amount.toFixed(2))) {
                return setRefundFeedback("Check PayFast refund options for this amount before submitting.", "error");
            }
            const bankDetails = {};
            if (currentRefundEligibility.method === "BANK_PAYOUT") {
                bankDetails.bank_account_holder = document.getElementById("refundBankHolder")?.value.trim() || "";
                bankDetails.bank_name = document.getElementById("refundBankName")?.value || "";
                bankDetails.bank_branch_code = document.getElementById("refundBranchCode")?.value.trim() || "";
                bankDetails.bank_account_number = document.getElementById("refundAccountNumber")?.value.trim() || "";
                bankDetails.bank_account_type = document.getElementById("refundAccountType")?.value || "";
                if (!bankDetails.bank_account_holder || !bankDetails.bank_name || !bankDetails.bank_branch_code
                    || !bankDetails.bank_account_number || !bankDetails.bank_account_type) {
                    return setRefundFeedback("Complete all bank payout fields before submitting this refund.", "error");
                }
            }
            if (!confirm(`Submit a PayFast refund of ${money(amount)} for order #${currentReviewOrderId}?`)) return;
            target.disabled = true;
            setRefundFeedback("Sending the refund request to PayFast…", "info");
            const result = await apiPost(`/staff/orders/${currentReviewOrderId}/refund`, { amount, reason, bank_details: bankDetails });
            target.disabled = false;
            if (result?.success) {
                await openOrderReview(currentReviewOrderId);
                setRefundFeedback("PayFast accepted the refund request. Use Check PayFast status to confirm settlement.", "success");
                await loadOrders();
            } else {
                const error = result?.error || "PayFast could not confirm the refund request.";
                setRefundFeedback(error, "error");
            }
        } else if (target.matches(".check-refund-status-btn") && currentReviewOrderId) {
            target.disabled = true;
            setRefundFeedback("Checking refund history with PayFast…", "info");
            const result = await apiGet(`/staff/orders/${currentReviewOrderId}/refund-status`);
            target.disabled = false;
            if (result?.success) {
                await openOrderReview(currentReviewOrderId);
                setRefundFeedback("PayFast refund history is up to date.", "success");
            } else setRefundFeedback(result?.error || "Could not verify refund status with PayFast.", "error");
        } else if (target.matches(".save-status-btn") && currentReviewOrderId) {
            const next = document.getElementById("statusSelect")?.value;
            if (!next) return;
            const result = await apiPost(`/staff/orders/${currentReviewOrderId}/advance`, { status: next });
            if (showResult(result)) { closeModal("#orderModal"); await loadOrders(); }
        }
    }, true);

    document.addEventListener("submit", async (event) => {
        const form = event.target;
        if (form.id === "supportTicketStatusForm" || form.id === "supportTicketReplyForm") {
            event.preventDefault(); event.stopImmediatePropagation();
            const ticketId = form.dataset.ticketId;
            let result;
            if (form.id === "supportTicketStatusForm") {
                result = await apiPut(`/admin/support/tickets/${ticketId}/status`, { status: form.elements.namedItem("status").value });
            } else {
                result = await apiPost(`/admin/support/tickets/${ticketId}/replies`, { message: form.elements.namedItem("message").value.trim() });
            }
            if (showResult(result)) { await openSupportTicket(ticketId); await loadSupportTickets(); }
            return;
        }
        const id = editingId;
        let result;
        if (form.id === "adminApiSettingsForm") {
            event.preventDefault(); event.stopImmediatePropagation();
            if (settingsActionInFlight) return;
            const body = {};
            new FormData(form).forEach((value, key) => {
                const input = form.elements.namedItem(key);
                body[key] = input.type === "checkbox" ? input.checked : input.type === "number" ? Number(value) : value;
            });
            ["ordering_enabled", "enforce_minimum_order", "admin_email_2fa_enabled" ].forEach((key) => {
                body[key] = Boolean(form.elements.namedItem(key).checked);
            });
            body.trading_hours = [...form.querySelectorAll(".hr")].map((row, index) => ({
                weekday: index + 1,
                is_open: row.querySelector("[data-open-weekday]").checked,
                open_time: row.querySelector('[data-hour-field="open_time"]').value,
                close_time: row.querySelector('[data-hour-field="close_time"]').value
            }));
            settingsActionInFlight = true;
            settingsAction = "saving";
            updateSettingsActionState();
            try {
                result = await apiPut("/admin/settings", body);
                if (showResult(result)) {
                    await loadSettings();
                    const toast = document.getElementById("toast");
                    if (toast) {
                        toast.querySelector("span").textContent = "Settings saved";
                        toast.classList.add("show");
                        window.setTimeout(() => toast.classList.remove("show"), 2500);
                    }
                } else if (result?.status === 0 || result?.status >= 500) {
                    if (await loadSettings()) {
                        window.foodByKNotify?.("The save result was uncertain. Settings were reloaded from the server; review the current values.", "error", 0);
                    }
                }
            } finally {
                settingsActionInFlight = false;
                settingsAction = null;
                updateSettingsActionState();
            }
            return;
        } else if (form.id === "commissionConfigForm") {
            event.preventDefault(); event.stopImmediatePropagation();
            const payfastPercent = Number(form.elements.namedItem("payfast_percent").value);
            const embeddedMenuPercent = Number(form.elements.namedItem("embedded_menu_rate_percent").value);
            if (!Number.isFinite(payfastPercent) || payfastPercent < 0 || payfastPercent >= 100) {
                return alert("Enter a PayFast percentage assumption between 0 and 100.");
            }
            if (!Number.isFinite(embeddedMenuPercent) || embeddedMenuPercent < 0 || embeddedMenuPercent >= 100) {
                return alert("Enter an embedded menu rate between 0 and 100.");
            }
            const body = {
                expected_revision: Number(form.elements.namedItem("expected_revision").value),
                enabled: form.elements.namedItem("enabled").checked,
                reference_base_subtotal: form.elements.namedItem("reference_base_subtotal").value,
                embedded_menu_rate_bps: Math.round(embeddedMenuPercent * 100),
                payfast_percent_bps: Math.round(payfastPercent * 100),
                payfast_fixed_fee: form.elements.namedItem("payfast_fixed_fee").value,
                whatsapp_per_order: form.elements.namedItem("whatsapp_per_order").value,
                email_cost: form.elements.namedItem("email_cost").value,
                reason: form.elements.namedItem("reason").value.trim()
            };
            result = await apiPut("/admin/commission/config", body);
            if (showResult(result)) {
                await loadCommissionSettings(
                    document.querySelector(".dashboard-content"),
                    document.getElementById("fbkNav")
                );
            }
            return;
        } else if (form.id === "categoryForm") {
            event.preventDefault(); event.stopImmediatePropagation();
            const category = window.adminCategories?.find((item) => Number(item.id) === Number(id));
            const body = { name: document.getElementById("categoryName").value.trim(), description: document.getElementById("categoryDescription").value.trim(), display_order: category?.display_order ?? 999 };
            result = id ? await apiPut(`/admin/categories/${id}`, body) : await apiPost("/admin/categories", body);
            if (showResult(result)) { closeModal("#categoryModal"); await loadCategories(); }
        } else if (form.id === "menuForm") {
            event.preventDefault(); event.stopImmediatePropagation();
            const product = window.adminProducts?.find((item) => Number(item.id) === Number(id));
            let imageUrl = document.getElementById("itemImage").value.trim() || null;
            const imageFile = document.getElementById("itemImageFile")?.files?.[0];
            if (imageFile) {
                const upload = await uploadProductImage(imageFile);
                if (!showResult(upload)) return;
                imageUrl = upload.data.key;
            }
            const optionRows = [...(document.getElementById("itemOptions")?.querySelectorAll(".optional-extra-row") || [])];
            const options = [];
            for (const row of optionRows) {
                const name = row.querySelector(".item-option-name")?.value.trim() || "";
                const priceText = row.querySelector(".item-option-price")?.value.trim() || "";
                if (!name && !priceText) continue;
                if (!name || !priceText) return alert("Enter both a name and price for each extra. Use 0.00 for a free extra.");
                options.push({ name, price_delta: Number(priceText) });
            }
            if (options.some((option) => !option.name || !Number.isFinite(option.price_delta) || option.price_delta < 0)) {
                return alert("Enter a valid name and a non-negative price for each extra.");
            }
            const body = { category_id: Number(document.getElementById("itemCategory").value), name: document.getElementById("itemName").value.trim(), description: document.getElementById("itemDescription").value.trim(), base_price: Number(document.getElementById("itemPrice").value), image_url: imageUrl, is_available: product?.is_available ?? true, status: product?.status || "active", options };
            result = id ? await apiPut(`/admin/products/${id}`, body) : await apiPost("/admin/products", body);
            if (showResult(result)) { closeModal("#menuModal"); await loadProducts(); }
        } else if (form.id === "promotionForm") {
            event.preventDefault(); event.stopImmediatePropagation();
            const type = document.getElementById("promotionType").value;
            const valueRequired = ["percentage", "fixed_amount"].includes(type);
            const body = {
                code: document.getElementById("promotionName").value.trim().toUpperCase(),
                discount_type: type,
                discount_value: valueRequired ? Number(document.getElementById("promotionDiscount").value || 0) : 0,
                target_product_ids: [...(document.getElementById("promotionProducts")?.selectedOptions || [])].map((option) => Number(option.value)),
                start_date: document.getElementById("promotionStartDate").value || null,
                end_date: document.getElementById("promotionEndDate").value || null,
                is_active: document.getElementById("promotionStatus").value === "active"
            };
            result = id ? await apiPut(`/admin/promotions/${id}`, body) : await apiPost("/admin/promotions", body);
            if (showResult(result)) { closeModal("#promotionModal"); await loadPromotions(); }
        } else if (form.id === "userForm") {
            event.preventDefault(); event.stopImmediatePropagation();
            const body = { full_name: document.getElementById("userName").value.trim(), email: document.getElementById("userEmail").value.trim(), role: document.getElementById("userRole").value };
            result = id ? await apiPut(`/admin/staff/${id}`, body) : await apiPost("/admin/staff", body);
            if (showResult(result)) { closeModal("#userModal"); await loadStaff(); if (!id) alert("An account setup email was sent to the new user."); }
        }
    }, true);

    document.querySelectorAll(".sidebar-bottom .logout").forEach((link) => link.href = "../pages/auth/login.html");
    document.querySelectorAll("#userRole option[value='manager']").forEach((option) => option.remove());
    const password = document.getElementById("userPassword");
    if (password) password.closest(".form-group")?.replaceChildren(document.createTextNode("A secure account setup link is emailed to the new staff member."));
    try {
        if (pageLoaders[page]) await pageLoaders[page]();
        if (role === "staff") {
            await installStaffPush();
            await checkUnacknowledgedStaffOrders();
            const refreshStaffOrders = async () => {
                if (document.visibilityState !== "visible" || staffAcknowledgementInFlight) return;
                staffAcknowledgementInFlight = true;
                try {
                await checkUnacknowledgedStaffOrders();
                const focusedOrderControl = document.activeElement?.closest(
                    "#ordersTable, #orderSearch, .filter-buttons, .order-view-tabs, #ordersPreviousPage, #ordersNextPage, #orderModal"
                );
                if (page === "orders.html" && !focusedOrderControl) await loadOrders();
                } finally {
                    staffAcknowledgementInFlight = false;
                }
            };
            // Keep the pending-order alert check active across staff pages. Only the
            // orders page refreshes its full list and analytics inside refreshStaffOrders.
            staffOrderPoller = window.setInterval(refreshStaffOrders, 60000);
            document.addEventListener("visibilitychange", () => {
                window.clearInterval(staffOrderPoller);
                if (document.visibilityState === "visible") {
                    refreshStaffOrders();
                    staffOrderPoller = window.setInterval(refreshStaffOrders, 60000);
                }
            });
            window.addEventListener("pagehide", () => window.clearInterval(staffOrderPoller), { once: true });
        }
        if (initialDataLoadError) {
            showLoadingError("Live data could not be loaded. Check your connection, then try again.");
        } else {
            loadingState?.remove();
        }
    } catch (error) {
        console.error("Unable to load the current admin page data.", error);
        showLoadingError("Live data could not be loaded. Check your connection, then try again.");
    } finally {
        isInitialPageLoad = false;
    }
    if (page === "support-tickets.html") {
        let supportRefreshTimer = null;
        let supportRefreshInFlight = false;
        const refreshSupportTickets = async (silent = true) => {
            if (supportRefreshInFlight) return;
            supportRefreshInFlight = true;
            try { await loadSupportTickets(silent); }
            finally { supportRefreshInFlight = false; }
        };
        const scheduleSupportRefresh = () => {
            window.clearTimeout(supportRefreshTimer);
            if (document.visibilityState !== "visible") return;
            supportRefreshTimer = window.setTimeout(async () => {
                await refreshSupportTickets(true);
                scheduleSupportRefresh();
            }, 60000);
        };
        document.addEventListener("visibilitychange", () => {
            window.clearTimeout(supportRefreshTimer);
            if (document.visibilityState === "visible") {
                refreshSupportTickets(true).finally(scheduleSupportRefresh);
            }
        });
        document.getElementById("supportStatusFilter")?.addEventListener("change", () => {
            refreshSupportTickets(false);
        });
        window.addEventListener("pagehide", () => window.clearTimeout(supportRefreshTimer), { once: true });
        scheduleSupportRefresh();
    }
    document.getElementById("slotDate")?.addEventListener("change", loadReviewSlots);
    document.getElementById("slotSelect")?.addEventListener("change", () => {
        const button = document.querySelector(".confirm-time-btn");
        if (button) button.disabled = !document.getElementById("slotSelect")?.value;
    });
    document.getElementById("reportPeriod")?.addEventListener("change", loadReports);

    const updatePromotionValueUI = () => {
        const type = document.getElementById("promotionType")?.value;
        const input = document.getElementById("promotionDiscount");
        const label = document.getElementById("promotionValueLabel");
        const help = document.getElementById("promotionValueHelp");
        const typeHelp = document.getElementById("promotionTypeHelp");
        const group = document.getElementById("promotionValueGroup");
        const required = type === "percentage" || type === "fixed_amount";
        if (group) group.hidden = !required;
        if (input) {
            input.required = required;
            input.disabled = !required;
            input.min = "0.01";
            if (type === "percentage") input.max = "100";
            else if (type === "fixed_amount") input.max = "999999.99";
        }
        if (label) label.textContent = type === "fixed_amount" ? "DISCOUNT AMOUNT (RAND)" : "DISCOUNT PERCENTAGE";
        if (help) help.textContent = type === "fixed_amount"
            ? "Enter the rand amount to discount from eligible items. The discount cannot exceed their total."
            : "Enter a value greater than 0 and no more than 100.";
        if (typeHelp) typeHelp.textContent = type === "percentage"
            ? "Percentage off the eligible item subtotal."
            : type === "fixed_amount"
                ? "Rand amount off eligible items, capped at their subtotal."
                : type === "buy_one_get_one"
                    ? "For each eligible product, buy two and the lower-priced unit is free."
                    : "Choose a supported menu-item offer.";
    };
    document.getElementById("promotionType")?.addEventListener("change", updatePromotionValueUI);
    updatePromotionValueUI();

    const filterRows = (bodySelector, searchSelector, statusSelector, roleSelector) => {
        const body = document.querySelector(bodySelector);
        const query = (document.querySelector(searchSelector)?.value || "").toLowerCase();
        const status = document.querySelector(statusSelector)?.value || "all";
        const role = document.querySelector(roleSelector)?.value || "all";
        body?.querySelectorAll("tr").forEach((row) => {
            const text = row.textContent.toLowerCase();
        row.hidden = !text.includes(query)
                || (status !== "all" && row.dataset.status !== status)
                || (role !== "all" && row.dataset.role !== role);
        });
    };
    document.getElementById("orderSearch")?.addEventListener("input", () => filterRows("#ordersTable tbody", "#orderSearch", null, null));
    document.getElementById("refreshOrdersBtn")?.addEventListener("click", async (event) => {
        const button = event.currentTarget;
        button.disabled = true;
        try { await loadOrders(); }
        finally { button.disabled = false; }
    });
    document.querySelectorAll("[data-orders-view]").forEach((tab) => {
        tab.addEventListener("click", () => {
            ordersView = tab.dataset.ordersView === "all" ? "all" : "today";
            orderOffset = 0;
            document.querySelectorAll("[data-orders-view]").forEach((item) => {
                const isActive = item === tab;
                item.classList.toggle("active", isActive);
                item.setAttribute("aria-pressed", String(isActive));
            });
            const title = document.getElementById("ordersTableTitle");
            if (title) title.textContent = ordersView === "today" ? "Today's Orders" : "All Orders";
            const search = document.getElementById("orderSearch");
            if (search) search.value = "";
            loadOrders();
        });
    });
    document.getElementById("ordersPreviousPage")?.addEventListener("click", () => {
        orderOffset = Math.max(0, orderOffset - orderPageSize);
        loadOrders();
    });
    document.getElementById("ordersNextPage")?.addEventListener("click", () => {
        orderOffset += orderPageSize;
        loadOrders();
    });
    document.getElementById("customerSearch")?.addEventListener("input", () => filterRows("#customerTableBody", "#customerSearch", "#customerStatusFilter", null));
    document.getElementById("customerStatusFilter")?.addEventListener("change", () => filterRows("#customerTableBody", "#customerSearch", "#customerStatusFilter", null));
    document.getElementById("userSearch")?.addEventListener("input", () => filterRows("#userTableBody", "#userSearch", null, "#userRoleFilter"));
    document.getElementById("userRoleFilter")?.addEventListener("change", () => filterRows("#userTableBody", "#userSearch", null, "#userRoleFilter"));
    document.getElementById("promotionSearch")?.addEventListener("input", () => filterRows("#promotionTableBody", "#promotionSearch", null, null));
    document.getElementById("categorySearch")?.addEventListener("input", () => filterRows("#categoryTable tbody", "#categorySearch", null, null));

    document.addEventListener("click", (event) => {
        const filter = event.target.closest(".menu-filter-btn, .filter-btn");
        if (!filter) return;
        event.preventDefault(); event.stopImmediatePropagation();
        const isMenu = filter.classList.contains("menu-filter-btn");
        const selector = isMenu ? ".menu-filter-btn" : ".filter-btn";
        document.querySelectorAll(selector).forEach((button) => button.classList.remove("active"));
        filter.classList.add("active");
        if (isMenu) {
            applyMenuFilters();
        } else {
            document.querySelectorAll("#ordersTable tbody tr").forEach((row) => {
                row.hidden = filter.dataset.filter !== "all" && row.dataset.status !== filter.dataset.filter;
            });
        }
    }, true);
    document.getElementById("menuSearch")?.addEventListener("input", () => {
        applyMenuFilters();
    });
    document.getElementById("menuAvailabilityFilter")?.addEventListener("change", applyMenuFilters);
};

if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initializeAdminLive, { once: true });
} else {
    initializeAdminLive();
}

