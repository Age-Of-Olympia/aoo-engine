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

/** An element with its properties and what it holds. */
export function make(tag, properties = {}, ...children) {
    const made = Object.assign(element(tag), properties);
    made.append(...children);
    return made;
}

/** A cell made at the end of a table's row. */
export function cell(row, tag, properties = {}, ...children) {
    const made = make(tag, properties, ...children);
    row.append(made);
    return made;
}
