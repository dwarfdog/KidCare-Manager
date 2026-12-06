// Assemble un composant Alpine a partir de plusieurs parties. Les accesseurs (get x() {...}) restent des
// accesseurs: un simple { ...partie } les remplacerait par leur valeur du moment.
export const compose = (...parts) => parts.reduce((target, part) => Object.defineProperties(target, Object.getOwnPropertyDescriptors(part)), {});
