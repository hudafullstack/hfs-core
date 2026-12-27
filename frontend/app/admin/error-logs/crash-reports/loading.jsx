import { Skeleton } from "@/components/ui/skeleton";
import { SkHeader, SkSummary } from "@/components/ui/skeleton-kit";

export default function Loading() {
  return (
    <div className="space-y-6" aria-busy="true">
      <div className="space-y-3">
        <Skeleton className="h-4 w-24" />
        <SkHeader />
      </div>
      <SkSummary buttons={1} />
      <div className="grid gap-6 @3xl/page:grid-cols-2">
        <Skeleton className="h-64 rounded-xl" />
        <Skeleton className="h-64 rounded-xl" />
      </div>
      <Skeleton className="h-48 rounded-xl" />
    </div>
  );
}
