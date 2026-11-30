document.addEventListener("DOMContentLoaded", () => {
    const byId = (id) => document.getElementById(id);
    const profileForm = byId("profileForm");
    const profileMessage = byId("profileMessage");
    const policyCard = byId("policyAcceptanceCard");
    const policyForm = byId("policyAcceptanceForm");
    const policyMessage = byId("policyMessage");
    const deleteForm = byId("deleteAccountForm");
    const deleteMessage = byId("deleteAccountMessage");
    if (!profileForm) return;
    ["accountFirstName", "accountLastName", "accountEmail", "accountPhone"].forEach((id) => byId(id)?.classList.add("skeleton", "skeleton-line"));
    const showMessage = (node, message, isError = false) => {
        node.textContent = message;
        node.hidden = false;
        node.classList.toggle("is-error", isError);
        window.foodByKNotify?.(message, isError ? "error" : "success");
    };

    const setProfile = (user) => {
        const fullName = String(user.full_name || user.name || "").trim();
        const nameParts = fullName.split(/\s+/).filter(Boolean);
        byId("profileName").value = fullName;
        byId("profileEmail").value = user.email || "";
        byId("profilePhone").value = user.phone || "";
        byId("accountFirstName").textContent = nameParts[0] || "—";
        byId("accountLastName").textContent = nameParts.slice(1).join(" ") || "—";
        byId("accountEmail").textContent = user.email || "—";
        byId("accountPhone").textContent = user.phone || "Not added";
        ["accountFirstName", "accountLastName", "accountEmail", "accountPhone"].forEach((id) => byId(id).classList.remove("skeleton"));
        document.querySelector(".account-info")?.setAttribute("aria-busy", "false");
    };

    const setFormDisabled = (form, disabled) => {
        form.querySelectorAll("input, button").forEach((field) => {
            field.disabled = disabled;
        });
    };

    async function loadAccount() {
        const result = await getCurrentUser();
        if (!result.success) {
            showMessage(profileMessage, result.error || "Log in to manage your account.", true);
            setFormDisabled(profileForm, true);
            return;
        }

        setProfile(result.data);
        if (result.data.policy_acceptance_required) {
            policyCard.hidden = false;
            document.querySelectorAll(".account-page > .account-container > .account-card:not(#policyAcceptanceCard)").forEach((card) => card.hidden = true);
        }
        localStorage.setItem("foodByKUser", JSON.stringify({ id: result.data.id, role: result.data.role }));
        if (result.data.policy_acceptance_required) return;
    }

    loadAccount();

    policyForm?.addEventListener("submit", async (event) => {
        event.preventDefault();
        const button = byId("savePolicyChoices");
        button.disabled = true;
        button.innerHTML = 'Saving your choices <span class="policy-button-spinner" aria-hidden="true"></span>';
        const result = await apiPost("/account/policies", {
            terms_accepted: byId("accountTermsAccepted").checked,
            privacy_notice_acknowledged: byId("accountPrivacyAcknowledged").checked
        });
        if (!result.success) {
            showMessage(policyMessage, result.error || "Unable to save your choices.", true);
            button.disabled = false;
            button.innerHTML = 'Continue to my account <span class="ui-arrow ui-arrow-right" aria-hidden="true"></span>';
            return;
        }
        window.location.replace("account.html");
    });

    deleteForm?.addEventListener("submit", async (event) => {
        event.preventDefault();
        if (!byId("confirmAccountDeletion").checked) return;
        const button = deleteForm.querySelector('button[type="submit"]');
        button.disabled = true;
        button.textContent = "Deleting...";
        const result = await apiDelete("/account", { password: byId("deleteAccountPassword").value });
        if (!result.success) {
            showMessage(deleteMessage, result.error || "Unable to delete this account.", true);
            button.disabled = false;
            button.textContent = "Delete my account";
            return;
        }
        localStorage.removeItem("foodByKUser");
        clearSessionToken();
        window.location.replace("../../src/index.html");
    });

    profileForm.addEventListener("submit", async (event) => {
        event.preventDefault();
        const button = byId("saveProfileButton");
        button.disabled = true;
        button.textContent = "Saving...";
        const result = await apiPut("/account/profile", {
            full_name: byId("profileName").value.trim(),
            email: byId("profileEmail").value.trim(),
            phone: byId("profilePhone").value.trim() || null
        });
        button.disabled = false;
        button.textContent = "Save account details";

        if (!result.success) {
            showMessage(profileMessage, result.error || "Unable to save your account details.", true);
            return;
        }

        setProfile(result.data);
        localStorage.setItem("foodByKUser", JSON.stringify({ id: result.data.id, role: result.data.role }));
        showMessage(profileMessage, "Your account details have been saved.");
    });

});
