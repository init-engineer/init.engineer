// The address may have changed while the editor was open. Keep the draft on screen.
export function promptForVerification(error) {
  const { status, data } = error.response || {};
  if (status !== 403 || data?.code !== "email_verification_required") {
    return false;
  }

  Swal.fire({
    icon: "warning",
    text: data.message,
    confirmButtonText: "驗證信箱或重寄驗證信",
    showCancelButton: true,
    cancelButtonText: "返回編輯",
  }).then(({ isConfirmed }) => {
    if (isConfirmed) {
      const target = new URL(data.redirect, window.location.origin);
      if (target.origin === window.location.origin) {
        window.open(target.href, "_blank", "noopener");
      }
    }
  });
  return true;
}
