/* DOM helpers shared by the HUD's modules. */

/** An element with its class and text, built without parsing any HTML. */
export function element(tag, className = '', text = undefined) {
    const node = document.createElement(tag);
    if (className) {
        node.className = className;
    }
    if (text !== undefined) {
        node.textContent = text;
    }
    return node;
}
