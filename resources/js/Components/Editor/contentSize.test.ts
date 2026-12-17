import assert from "node:assert/strict";
import test from "node:test";
import { contentSize } from "./contentSize.ts";

test("no dice nada mientras queda sitio de sobra, ni si no hay límite", () => {
    assert.equal(contentSize("a".repeat(79), 100), null);
    assert.equal(contentSize("a".repeat(1000), undefined), null);
});

test("avisa al acercarse y al pasarse", () => {
    assert.deepEqual(contentSize("a".repeat(90 * 1024), 100 * 1024), {
        message: "El texto ocupa 90 KB de los 100 KB que admite.",
        isOver: false,
    });
    assert.equal(contentSize("a".repeat(100), 100)?.isOver, false);
    assert.equal(contentSize("a".repeat(101), 100)?.isOver, true);
});

test("mide bytes, no caracteres", () => {
    assert.equal(contentSize("ñ".repeat(50), 100)?.isOver, false);
    assert.equal(contentSize("ñ".repeat(51), 100)?.isOver, true);
    assert.equal(contentSize("😀".repeat(26), 100)?.isOver, true);
});
