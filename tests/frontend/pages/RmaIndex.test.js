import { describe, expect, it, vi } from "vitest";
import RmaIndex from "@/Pages/Admin/Rma/Index.vue";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import { route } from "@/Utils/routes";
import {
    NAVIGATION_PERMISSIONS,
    canAccessNavigationItem,
    findActiveNavigationHref,
} from "@/Utils/navigation";
import { mountWithApp } from "../helpers/mount.js";
import { inertiaPage } from "../mocks/inertia.js";
import hu from "../../../lang/hu.json";
import en from "../../../lang/en.json";

const state = vi.hoisted(() => ({ locale: "hu" }));
vi.mock("laravel-vue-i18n", async () => {
    const { default: hungarian } = await import("../../../lang/hu.json");
    const { default: english } = await import("../../../lang/en.json");
    return {
        trans: (key) =>
            (state.locale === "hu" ? hungarian : english)[key] || key,
    };
});

describe("RMA entry and navigation", () => {
    it.each([
        ["hu", hu],
        ["en", en],
    ])(
        "resolves the real localized page with the existing admin layout: %s",
        (locale, messages) => {
            state.locale = locale;
            inertiaPage.props.auth = {
                permissions: ["repair-requests.view", "repair-orders.view"],
                roles: [],
            };
            const wrapper = mountWithApp(RmaIndex, {
                props: {
                    capabilities: {
                        viewCases: true,
                        openCase: false,
                        viewOrders: true,
                        warranty: false,
                    },
                },
                global: {
                    stubs: {
                        AdminLayout: {
                            name: "AdminLayout",
                            template: "<main><slot /></main>",
                        },
                    },
                    mocks: { $t: (key) => messages[key] || key },
                },
            });
            expect(
                wrapper.findComponent({ name: "AdminLayout" }).exists(),
            ).toBe(true);
            expect(wrapper.get("h1").text()).toBe(
                messages["rma.entry.heading"],
            );
            expect(document.title).toContain(messages["rma.entry.title"]);
            expect(wrapper.text()).toContain(messages["rma.entry.view_cases"]);
            expect(wrapper.text()).toContain(messages["rma.ui.order"]);
            expect(wrapper.text()).not.toContain(
                messages["rma.entry.view_orders"],
            );
            expect(wrapper.text()).not.toContain(
                messages["rma.entry.open_case"],
            );
            expect(wrapper.text()).not.toContain(
                messages["rma.entry.warranty"],
            );

            expect(wrapper.text()).toContain(messages["rma.entry.employee"]);
            expect(wrapper.findAll("nav button").length).toBeGreaterThan(0);
            wrapper.unmount();
        },
    );
    it("matches the server entry permission OR for all sixteen combinations; override alone is insufficient", () => {
        const permissions = [
            "repair-requests.view",
            "repair-requests.create",
            "repair-orders.view",
            "repair-orders.warranty",
        ];
        expect(NAVIGATION_PERMISSIONS["navigation.rma"]).toEqual(permissions);
        for (let mask = 0; mask < 16; mask++) {
            const granted = permissions.filter(
                (_, index) => mask & (1 << index),
            );
            granted.push("repair-orders.warranty-override");
            expect(
                canAccessNavigationItem(
                    { labelKey: "navigation.rma" },
                    granted,
                ),
            ).toBe(mask !== 0);
        }
        expect(
            canAccessNavigationItem(
                { labelKey: "navigation.rma" },
                [],
                ["super-admin"],
            ),
        ).toBe(true);
        expect(
            findActiveNavigationHref(
                [
                    { href: route("admin.rma.index") },
                    { href: "/admin/inventory" },
                ],
                "/admin/rma?tab=about",
            ),
        ).toBe("/admin/rma");
        expect(
            findActiveNavigationHref(
                [{ href: route("admin.rma.index") }],
                "/admin/rma-other",
            ),
        ).toBeUndefined();
    });
    it("renders only the real RMA entry link for its permission and retains existing admin navigation", () => {
        state.locale = "hu";
        inertiaPage.props = {
            auth: {
                permissions: ["repair-requests.create", "inventory.view"],
                roles: [],
            },
        };
        inertiaPage.url = "/admin/rma";
        const wrapper = mountWithApp(AdminLayout, {
            global: {
                stubs: {
                    Link: {
                        props: ["href"],
                        template: "<a :href='href'><slot /></a>",
                    },
                    Button: true,
                    Menu: true,
                    Avatar: true,
                    TopbarLocaleSwitch: true,
                    FlashToast: true,
                },
            },
        });
        const link = wrapper.get('nav a[href="/admin/rma"]');
        expect(link.text()).toBe(hu["navigation.rma"]);
        expect(link.attributes("aria-current")).toBe("page");
        expect(wrapper.find('nav a[href="/admin/inventory"]').exists()).toBe(
            true,
        );
        expect(wrapper.find('nav a[href="/admin/users"]').exists()).toBe(false);
        inertiaPage.props = {
            auth: {
                permissions: ["repair-orders.warranty-override"],
                roles: [],
            },
        };
        return wrapper.vm.$nextTick().then(() => {
            expect(wrapper.find('nav a[href="/admin/rma"]').exists()).toBe(
                false,
            );
        });
    });
});
