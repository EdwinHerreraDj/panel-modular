import assert from "node:assert/strict";
import test from "node:test";
import { getSchema, resolveExtensions } from "@tiptap/react";
import { editorExtensions } from "./extensions.ts";

test("ninguna extensión del editor está registrada dos veces", (t) => {
    const warn = t.mock.method(console, "warn", () => undefined);

    const names = resolveExtensions(editorExtensions("")).map(
        (extension) => extension.name,
    );

    assert.deepEqual(
        names.filter((name, index) => names.indexOf(name) !== index),
        [],
    );
    assert.equal(warn.mock.callCount(), 0);
});

test("los enlaces conservan su configuración", () => {
    const link = resolveExtensions(editorExtensions("")).find(
        (extension) => extension.name === "link",
    );

    assert.equal(link?.options.openOnClick, false);
    assert.equal(link?.options.autolink, true);
    assert.equal(link?.options.HTMLAttributes.rel, "noopener noreferrer");
    assert.ok(link?.options.protocols.includes("tel"));
});

test("el editor entiende todo lo que se puede guardar desde él", () => {
    const schema = getSchema(editorExtensions(""));

    for (const node of [
        "heading",
        "bulletList",
        "orderedList",
        "blockquote",
        "codeBlock",
        "image",
        "youtube",
    ]) {
        assert.ok(schema.nodes[node], node);
    }

    for (const mark of [
        "bold",
        "italic",
        "strike",
        "underline",
        "code",
        "link",
    ]) {
        assert.ok(schema.marks[mark], mark);
    }
});

test("las imágenes del texto se cargan al acercarse a ellas", () => {
    const image = resolveExtensions(editorExtensions("")).find(
        (extension) => extension.name === "image",
    );

    assert.equal(image?.options.HTMLAttributes.loading, "lazy");
});
