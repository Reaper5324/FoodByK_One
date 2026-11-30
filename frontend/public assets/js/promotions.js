document.addEventListener("DOMContentLoaded", async () => {
    const list = document.getElementById("promotionList");
    const message = document.getElementById("promotionsMessage");
    if (!list || !message) return;

    const setMessage = (text, isError = false) => {
        message.hidden = !text;
        message.textContent = text;
        message.classList.toggle("is-error", isError);
        if (text) window.foodByKNotify?.(text, isError ? "error" : "success");
    };

    const formatDate = (value) => {
        if (!value) return null;
        const date = new Date(`${String(value).slice(0, 10)}T00:00:00`);
        return Number.isNaN(date.getTime())
            ? null
            : date.toLocaleDateString(undefined, { day: "numeric", month: "short", year: "numeric" });
    };

    const discountLabel = (promotion) => {
        const value = Number(promotion.discount_value);
        switch (promotion.discount_type) {
            case "percentage":
                return `${value}% off`;
            case "fixed_amount":
                return `R${value.toFixed(2)} off`;
            case "buy_one_get_one":
                return "Buy one, get one free per paid item";
            default:
                return "Special offer";
        }
    };

    const createCard = (promotion, productsById) => {
        const article = document.createElement("article");
        article.className = "promotion-card";

        const kicker = document.createElement("p");
        kicker.className = "promotion-card-kicker";
        kicker.textContent = "Food by K special";

        const title = document.createElement("h2");
        title.textContent = discountLabel(promotion);

        const targetIds = Array.isArray(promotion.target_product_ids)
            ? promotion.target_product_ids.map(Number)
            : [];
        const targetNames = Array.isArray(promotion.target_product_names) ? promotion.target_product_names : [];
        const targetProducts = targetIds.map((id, index) => {
            const product = productsById.get(id);
            return product || (targetNames[index] ? { id, name: targetNames[index] } : null);
        }).filter(Boolean);
        let productGallery = null;
        if (targetProducts.length) {
            productGallery = document.createElement("div");
            productGallery.className = "promotion-products";
            productGallery.setAttribute("aria-label", "Menu items included in this offer");
            targetProducts.forEach((product) => {
                const itemLink = document.createElement("a");
                itemLink.className = "promotion-product";
                itemLink.href = `menu-item.html?id=${encodeURIComponent(product.id)}`;
                itemLink.setAttribute("aria-label", `View ${product.name} on the menu`);
                if (product.image_url) {
                    const image = document.createElement("img");
                    image.src = product.image_url;
                    image.alt = product.name || "Promotional menu item";
                    image.loading = "lazy";
                    image.addEventListener("error", () => image.remove(), { once: true });
                    itemLink.appendChild(image);
                } else {
                    const placeholder = document.createElement("span");
                    placeholder.className = "promotion-product-placeholder";
                    placeholder.setAttribute("aria-hidden", "true");
                    placeholder.textContent = "Food by K";
                    itemLink.appendChild(placeholder);
                }
                const name = document.createElement("span");
                name.textContent = product.name || "Menu item";
                itemLink.appendChild(name);
                productGallery.appendChild(itemLink);
            });
        }

        const eligibility = document.createElement("p");
        eligibility.className = "promotion-eligibility";
        const targets = Array.isArray(promotion.target_product_names) ? promotion.target_product_names : [];
        const appliesTo = targets.length ? `Applies to: ${targets.join(", ")}. ` : "Applies across eligible orders. ";
        const terms = promotion.discount_type === "buy_one_get_one"
            ? "Get one matching free item for every paid eligible item. One promotion code may be used per order."
            : "Discount is calculated at checkout.";
        eligibility.textContent = appliesTo + terms;

        const code = document.createElement("p");
        code.className = "promotion-code";
        code.textContent = String(promotion.code || "").toUpperCase();

        const validity = document.createElement("p");
        validity.className = "promotion-validity";
        const start = formatDate(promotion.start_date);
        const end = formatDate(promotion.end_date);
        validity.textContent = start && end
            ? `Valid ${start} – ${end}`
            : end
                ? `Valid until ${end}`
                : start
                    ? `Available from ${start}`
                    : "Available for a limited time. Check your total at checkout.";

        const apply = document.createElement("button");
        apply.type = "button";
        apply.className = "btn btn-primary";
        apply.append("Add to checkout ");
        const arrow = document.createElement("span");
        arrow.className = "ui-arrow ui-arrow-right";
        arrow.setAttribute("aria-hidden", "true");
        apply.appendChild(arrow);
        apply.addEventListener("click", () => {
            apply.disabled = true;
            apiPost("/promotions/validate-cart", { code: String(promotion.code || "").toUpperCase() }).then((validation) => {
                if (!validation?.success) {
                    apply.disabled = false;
                    setMessage(validation?.error || "This offer does not apply to your current cart.", true);
                    return;
                }
            try {
                sessionStorage.setItem("foodbykSelectedPromotion", String(promotion.code || "").toUpperCase());
            } catch (error) {
                apply.disabled = false;
                setMessage("Your browser could not save the offer. Please copy the code and enter it at checkout.", true);
                return;
            }
            apiGet("/cart").then((cart) => {
                apply.disabled = false;
                if (!cart?.success) {
                    setMessage("Sign in and add menu items to your cart before applying this offer at checkout.", true);
                    return;
                }
                if (Number(cart.data?.item_count || 0) < 1) {
                    setMessage("Your offer is saved. Add menu items to your cart, then continue to checkout to apply it.");
                    return;
                }
                window.location.assign("/pages/customer/checkout.html");
            }).catch(() => {
                apply.disabled = false;
                setMessage("We could not check your cart. Please try again before applying this offer.", true);
            });
            }).catch(() => {
                apply.disabled = false;
                setMessage("We could not verify this offer. Please try again.", true);
            });
        });

        article.append(kicker, title);
        if (productGallery) article.appendChild(productGallery);
        article.append(eligibility, code, validity, apply);
        return article;
    };

    try {
        const result = await apiGet("/promotions/active");
        if (!result?.success || !Array.isArray(result.data)) {
            throw new Error(result?.error || "We couldn’t load the current offers.");
        }
        const currentPromotions = result.data.filter((promotion) => promotion.discount_type !== "free_delivery");
        list.replaceChildren();
        list.setAttribute("aria-busy", "false");
        if (currentPromotions.length === 0) {
            setMessage("There are no current menu-item offers right now. Check back soon or browse the menu.");
            return;
        }

        const productsResult = await apiGet("/products").catch(() => null);
        const productsById = new Map(
            productsResult?.success && Array.isArray(productsResult.data)
                ? productsResult.data.map((product) => [Number(product.id), product])
                : []
        );
        currentPromotions.forEach((promotion) => list.appendChild(createCard(promotion, productsById)));
        setMessage("");
    } catch (error) {
        list.setAttribute("aria-busy", "false");
        setMessage(error.message || "We couldn’t load the current offers. Please try again later.", true);
    }
});
