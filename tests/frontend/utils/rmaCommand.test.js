import { describe, expect, it, vi } from "vitest";
import { createRmaCommand, validateRmaKey } from "@/Utils/rmaCommand";

describe("RMA command identity", () => {
    it("generates distinct cryptographic UUIDs for new logical commands", () => {
        const first = createRmaCommand({ members: [{ serial_number: "01" }] });
        const second = createRmaCommand({ members: [{ serial_number: "01" }] });
        expect(first.idempotencyKey).toMatch(
            /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/,
        );
        expect(first.idempotencyKey).not.toBe(second.idempotencyKey);
        expect(Object.isFrozen(first)).toBe(true);
    });
    it.each([
        " key ",
        "  ",
        "in\0side",
        "\0boundary\0",
        "é".repeat(64),
        "x".repeat(128),
    ])("preserves supported key bytes: %j", (key) => {
        expect(createRmaCommand({ value: null }, key).payload).toEqual({
            value: null,
            idempotency_key: key,
        });
    });
    it.each(["", null, 123, [], "é".repeat(65), "x".repeat(129)])(
        "rejects invalid keys without truncation: %j",
        (key) => {
            expect(() => validateRmaKey(key)).toThrow();
        },
    );
    it("retains nested submitted values independently from form changes and retry consumers", () => {
        const form = {
            members: [{ serial_id: "01", serial_number: "001" }],
            optional: null,
        };
        const command = createRmaCommand(form);
        const submitted = command.payload;
        form.members[0].serial_number = "changed";
        submitted.members[0].serial_id = 99;
        expect(command.payload).toEqual({
            ...form,
            members: [{ serial_id: "01", serial_number: "001" }],
            idempotency_key: command.idempotencyKey,
        });
        expect(command.payload).not.toHaveProperty("absent");
        expect(() => createRmaCommand(command.payload)).toThrow(TypeError);
    });
    it("fails rather than generating a predictable key when secure UUID is unavailable", () => {
        vi.spyOn(globalThis.crypto, "randomUUID").mockImplementation(() => {
            throw new Error("Unavailable");
        });
        expect(() => createRmaCommand({})).toThrow("Unavailable");
    });
});
