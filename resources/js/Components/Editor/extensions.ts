import type { Extensions } from "@tiptap/react";
import Image from "@tiptap/extension-image";
import Placeholder from "@tiptap/extension-placeholder";
import StarterKit from "@tiptap/starter-kit";
import Youtube from "@tiptap/extension-youtube";

/**
 * Lo que sabe hacer el editor.
 *
 * StarterKit ya trae los enlaces, así que se configuran aquí dentro. Registrar
 * además la extensión por separado la duplica: Tiptap avisa en la consola y no
 * garantiza con cuál de las dos configuraciones se queda.
 */
export function editorExtensions(placeholder: string): Extensions {
    return [
        StarterKit.configure({
            // El h1 lo pone el título del artículo en la página pública.
            heading: { levels: [2, 3, 4] },
            link: {
                openOnClick: false,
                autolink: true,
                protocols: ["http", "https", "mailto", "tel"],
                HTMLAttributes: { rel: "noopener noreferrer" },
            },
        }),
        // `lazy`: las del texto casi nunca están a la vista al abrir la página.
        Image.configure({ inline: false, HTMLAttributes: { loading: "lazy" } }),
        Youtube.configure({
            nocookie: true,
            modestBranding: true,
            width: 640,
            height: 360,
        }),
        Placeholder.configure({ placeholder }),
    ];
}
