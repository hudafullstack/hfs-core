// Shows what the real link would be told, which the plain link stub leaves out.
export default function AppLink({ href, prefetch, children }) {
  return <a href={href} data-prefetch={String(prefetch)}>{children}</a>;
}
export const useServerRestart = () => ({ start() {} });
export const rebootServer = async () => {};
