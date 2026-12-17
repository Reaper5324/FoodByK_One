document.addEventListener("DOMContentLoaded", () => {
    loadBusinessDetails();
    loadHomeMeals();
    loadHomePromotions();

    const modal = document.getElementById("latestPromotionModal");
    modal?.addEventListener("close", () => {
        rememberDismissedPromotion(modal.dataset.promotionId);
    });

    document.getElementById("closePromotionModal")?.addEventListener("click", () => {
        modal?.close();
    });
});

async function loadBusinessDetails() {
    if (typeof apiGet !== "function") return;
    const result = await apiGet("/business/settings").catch(() => null);
    if (!result?.success || !result.data) return;
    const { business_address: address, business_phone: phone, trading_hours: schedule } = result.data;
    const addressNode = document.getElementById("businessAddress");
    if (addressNode && address) addressNode.textContent = address;
    const hoursNode = document.getElementById("businessHours");
    if (hoursNode && Array.isArray(schedule) && schedule.length) {
        const days = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];
        hoursNode.textContent = schedule.map((day) => {
            const label = days[Number(day.weekday) - 1];
            return label ? `${label}: ${day.is_open ? `${String(day.open_time).slice(0, 5)}–${String(day.close_time).slice(0, 5)}` : "Closed"}` : null;
        }).filter(Boolean).join(" · ");
    }
    const phoneNode = document.getElementById("businessPhone");
    const phoneLink = document.getElementById("businessPhoneLink");
    const whatsappLink = document.getElementById("businessWhatsAppLink");
    if (phone && phoneNode && phoneLink && whatsappLink) {
        phoneNode.textContent = phone;
        const digits = phone.replace(/\D/g, "");
        const international = digits.startsWith("0") ? `27${digits.slice(1)}` : digits;
        if (international) {
            phoneLink.href = `https://wa.me/${international}`;
            whatsappLink.href = `https://wa.me/${international}`;
        }
    }
}

const localMealImages = {
    "bbl": "../images/menu/BBL.jpeg",
    "boxfresh": "../images/menu/BoxFresh.jpeg",
    "double sided cheese wrap": "../images/menu/DoubleSided_cheese_wrap.jpeg",
    "kay special": "../images/menu/Kay_special.jpeg",
    "platter for one": "../images/menu/Platter_for_one.jpeg"
};

async function loadHomeMeals() {
    const grid = document.getElementById("homeMealGrid");
    if (!grid || typeof API_BASE_URL === "undefined") return;
    const fallback = [...grid.children];
    grid.setAttribute("aria-busy", "true");
    grid.replaceChildren(...Array.from({ length: 3 }, () => {
        const card = document.createElement("div");
        card.className = "skeleton skeleton-card";
        card.setAttribute("aria-hidden", "true");
        card.appendChild(Object.assign(document.createElement("div"), { className: "skeleton skeleton-media" }));
        return card;
    }));

    try {
        const response = await fetch(`${API_BASE_URL}/products`, {
            headers: { Accept: "application/json" }
        });
        if (!response.ok) { grid.replaceChildren(...fallback); return; }

        const result = await response.json();
        if (!result.success || !Array.isArray(result.data) || result.data.length === 0) { grid.replaceChildren(...fallback); return; }

        const products = result.data
            .slice()
            .sort((a, b) => new Date(b.created_at || 0) - new Date(a.created_at || 0))
            .slice(0, 3);

        grid.replaceChildren(...products.map((product, index) => createMealCard(product, index)));
    } catch (error) {
        // The local menu highlights remain visible if the public API is unavailable.
        console.info("Home menu highlights are using the local fallback.");
        grid.replaceChildren(...fallback);
    } finally {
        grid.setAttribute("aria-busy", "false");
    }
}

function createMealCard(product, index) {
    const card = document.createElement("article");
    card.className = `meal-card${index === 0 ? " meal-card-featured" : ""}`;

    const link = document.createElement("a");
    link.className = "meal-image";
    link.href = "../pages/customer/menu.html";
    link.setAttribute("aria-label", `Browse ${product.name || "this meal"} on the menu`);

    const image = document.createElement("img");
    const productName = String(product.name || "");
    image.src = product.image_url || localMealImages[productName.toLowerCase()] || "../images/foodbyk.png";
    image.alt = productName ? `${productName} from Food by K` : "Food by K menu item";
    image.loading = "lazy";
    image.addEventListener("error", () => {
        image.src = "../images/foodbyk.png";
    }, { once: true });

    const badge = document.createElement("span");
    badge.className = "meal-image-label";
    badge.textContent = index === 0 ? "Fresh from our menu" : "Made with flavour";
    link.append(image, badge);

    const info = document.createElement("div");
    info.className = "meal-info";
    const details = document.createElement("div");
    const kicker = document.createElement("p");
    kicker.className = "meal-kicker";
    kicker.textContent = product.description || "A Food by K favourite";
    const title = document.createElement("h3");
    title.textContent = productName || "Something delicious";
    details.append(kicker, title);

    const price = document.createElement("strong");
    price.className = "meal-price";
    const numericPrice = Number(product.price);
    price.textContent = Number.isFinite(numericPrice)
        ? `${product.price_basis === "basket_starting_price" ? "From " : ""}R${numericPrice.toFixed(2).replace(/\.00$/, "")}`
        : "On the menu";
    const priceWrap = document.createElement("div");
    priceWrap.className = "meal-price-wrap";
    priceWrap.appendChild(price);
    if (product.price_basis === "menu_price_plus_service_fee") {
        const pricingNote = document.createElement("small");
        pricingNote.className = "meal-price-note";
        pricingNote.textContent = "Part of the order cost is included; any remaining service fee is shown in your cart.";
        priceWrap.appendChild(pricingNote);
    }
    info.append(details, priceWrap);
    card.append(link, info);
    return card;
}

async function loadHomePromotions() {
    const list = document.getElementById("homePromotionList");
    if (!list || typeof API_BASE_URL === "undefined") return;
    const fallback = [...list.children];
    list.setAttribute("aria-busy", "true");
    const placeholder = document.createElement("div");
    placeholder.className = "skeleton skeleton-card";
    placeholder.setAttribute("aria-hidden", "true");
    list.replaceChildren(placeholder);

    try {
        const response = await fetch(`${API_BASE_URL}/promotions/active`, {
            headers: { Accept: "application/json" }
        });
        if (!response.ok) { list.replaceChildren(...fallback); return; }

        const result = await response.json();
        if (!result.success || !Array.isArray(result.data) || result.data.length === 0) { list.replaceChildren(...fallback); return; }

        const promotions = result.data.filter((item) => item.discount_type !== "free_delivery").slice().sort((a, b) => {
            const dateDifference = new Date(b.created_at || 0) - new Date(a.created_at || 0);
            return dateDifference || Number(b.id || 0) - Number(a.id || 0);
        });
        showLatestPromotion(promotions[0]);
        list.replaceChildren(...promotions.slice(0, 2).map(createPromotionCard));
    } catch (error) {
        // Keep the inviting empty state if promotions cannot be loaded.
        console.info("Home promotions are using the default message.");
        list.replaceChildren(...fallback);
    } finally {
        list.setAttribute("aria-busy", "false");
    }
}

function showLatestPromotion(promotion) {
    const modal = document.getElementById("latestPromotionModal");
    if (!modal || typeof modal.showModal !== "function") return;

    const promotionId = String(promotion.id || promotion.code || "latest");
    if (isPromotionDismissed(promotionId)) return;

    const value = Number(promotion.discount_value);
    const type = promotion.discount_type;
    let title = "Food by K special";
    if (type === "percentage" && Number.isFinite(value)) title = `${value}% off`;
    else if (type === "fixed_amount" && Number.isFinite(value)) title = `R${value.toFixed(2).replace(/\.00$/, "")} off`;
    else if (type === "buy_one_get_one") title = "Buy one, get one free per paid item";
    else if (type === "free_delivery") return;

    document.getElementById("promotionModalTitle").textContent = title;
    document.getElementById("promotionModalDescription").textContent = promotionEligibilityText(promotion);
    document.getElementById("promotionModalCode").textContent = promotion.code ? `Use code: ${promotion.code}` : "Ask us how to claim this offer.";

    const expiry = document.getElementById("promotionModalExpiry");
    expiry.textContent = promotion.end_date ? `Available until ${formatPromotionDate(promotion.end_date)}` : "Available for a limited time";
    modal.dataset.promotionId = promotionId;
    modal.showModal();
}

function isPromotionDismissed(promotionId) {
    try {
        return sessionStorage.getItem("foodByKDismissedPromotion") === promotionId;
    } catch (error) {
        return false;
    }
}

function rememberDismissedPromotion(promotionId) {
    if (!promotionId) return;
    try {
        sessionStorage.setItem("foodByKDismissedPromotion", promotionId);
    } catch (error) {
        // Closing the dialog still works when browser storage is unavailable.
    }
}

function createPromotionCard(promotion) {
    const card = document.createElement("article");
    card.className = "promo-card";

    const badge = document.createElement("span");
    badge.className = "promo-card-label";
    badge.textContent = "A little something extra";

    const title = document.createElement("h3");
    const value = Number(promotion.discount_value);
    const type = promotion.discount_type;
    if (type === "percentage") title.textContent = `${value}% off`;
    else if (type === "fixed_amount") title.textContent = `R${value.toFixed(2).replace(/\.00$/, "")} off`;
    else if (type === "buy_one_get_one") title.textContent = "Buy one, get one free per paid item";
    else title.textContent = "Food by K special";

    const description = document.createElement("p");
    description.textContent = promotionEligibilityText(promotion);

    const code = document.createElement("span");
    code.className = "promo-code";
    code.textContent = `CODE: ${promotion.code || "ASK US"}`;

    card.append(badge, title, description, code);
    if (promotion.end_date) {
        const expiry = document.createElement("p");
        expiry.className = "promo-dates";
        expiry.textContent = `Available until ${formatPromotionDate(promotion.end_date)}`;
        card.append(expiry);
    }
    return card;
}

function promotionEligibilityText(promotion) {
    const targets = Array.isArray(promotion.target_product_names) ? promotion.target_product_names : [];
    const appliesTo = targets.length ? `Applies to ${targets.join(", ")}. ` : "Applies across eligible orders. ";
    const terms = promotion.discount_type === "buy_one_get_one"
        ? "Get one matching free item for every paid eligible item. One promotion code may be used per order."
        : "Discount is calculated at checkout.";
    return `${appliesTo}${terms}`;
}

function formatPromotionDate(dateValue) {
    const date = new Date(`${dateValue}T00:00:00`);
    return Number.isNaN(date.getTime())
        ? dateValue
        : new Intl.DateTimeFormat("en-ZA", { day: "numeric", month: "short", year: "numeric" }).format(date);
}
