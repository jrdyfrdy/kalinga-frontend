import { useEffect, useRef } from "react";

/**
 * Opens a <dialog> above everything else for as long as it is on the page. The browser keeps the
 * keyboard and screen readers inside it.
 *
 * Focus starts on the element marked data-autofocus, so that a stray Enter presses nothing.
 */
export const useModal = () => {
  const ref = useRef(null);

  useEffect(() => {
    const dialog = ref.current;
    if (!dialog) return undefined;

    if (!dialog.open) dialog.showModal();
    dialog.querySelector("[data-autofocus]")?.focus();
    return () => dialog.close();
  }, []);

  return ref;
};
