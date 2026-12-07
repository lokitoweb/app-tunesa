import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/providers.dart';
import '../../../core/utils/formatters.dart';
import '../../../core/utils/paged.dart';
import '../../../core/widgets/async_views.dart';
import '../../../core/widgets/page_padding.dart';
import '../../../core/widgets/skeleton.dart';
import '../../../core/widgets/status_chip.dart';
import '../../auth/presentation/auth_controller.dart';
import '../data/requisition_repository.dart';
import '../domain/models.dart';

final requisitionRepositoryProvider =
    Provider<RequisitionRepository>((ref) => RequisitionRepository(ref.watch(apiClientProvider)));

/// Mis requerimientos con scroll infinito (20 por página).
class RequisitionsController extends PagedController<Requisition> {
  @override
  Future<Paged<Requisition>> fetchPage(int page) => ref.read(requisitionRepositoryProvider).list(page: page);
}

final requisitionsProvider =
    AsyncNotifierProvider.autoDispose<RequisitionsController, Paged<Requisition>>(RequisitionsController.new);

final requisitionOptionsProvider =
    FutureProvider.autoDispose<RequisitionOptions>((ref) => ref.watch(requisitionRepositoryProvider).options());

/// Mis requerimientos y su estado. Se aprueban en el panel web.
class RequisitionsScreen extends ConsumerWidget {
  const RequisitionsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final requisitions = ref.watch(requisitionsProvider);
    final canCreate = ref.watch(authControllerProvider.select((s) => s.user?.canCreateRequisitions ?? false));

    return Scaffold(
      appBar: AppBar(title: const Text('Mis requerimientos')),
      floatingActionButton: canCreate
          ? FloatingActionButton.extended(
              onPressed: () async {
                final created = await context.push<bool>('/requisitions/new');
                if (created == true) ref.invalidate(requisitionsProvider);
              },
              icon: const Icon(Icons.add),
              label: const Text('Nuevo'),
            )
          : null,
      body: requisitions.whenSkeleton(
        loading: () => const SkeletonList(trailing: true),
        error: (e, _) => ErrorView(error: e, onRetry: () => ref.invalidate(requisitionsProvider)),
        data: (paged) {
          final list = paged.items;
          final controller = ref.read(requisitionsProvider.notifier);
          return RefreshIndicator(
            onRefresh: () => ref.refresh(requisitionsProvider.future),
            child: list.isEmpty
                ? ListView(children: [
                    const SizedBox(height: 80),
                    EmptyView(
                      icon: Icons.shopping_cart_outlined,
                      message: canCreate
                          ? 'Aún no tienes requerimientos.\nToca "Nuevo" para pedir lo que necesita tu agencia.'
                          : 'Aún no tienes requerimientos.',
                    ),
                  ])
                : NotificationListener<ScrollNotification>(
                    onNotification: (n) => loadMoreOnScroll(n, controller.loadMore),
                    child: ListView.builder(
                      padding: pagePadding(context, bottom: 96),
                      itemCount: list.length + 1,
                      itemBuilder: (_, i) => i < list.length
                          ? _RequisitionCard(requisition: list[i])
                          : LoadMoreFooter(
                              hasMore: paged.hasMore,
                              loading: paged.loadingMore,
                              error: paged.loadMoreError,
                              onLoadMore: () => controller.loadMore(retry: true),
                            ),
                    ),
                  ),
          );
        },
      ),
    );
  }
}

class _RequisitionCard extends StatelessWidget {
  const _RequisitionCard({required this.requisition});

  final Requisition requisition;

  @override
  Widget build(BuildContext context) {
    final r = requisition;
    final small = Theme.of(context).textTheme.bodySmall;

    return Card(
      margin: const EdgeInsets.only(bottom: 12),
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            Expanded(child: Text(r.code, style: Theme.of(context).textTheme.titleSmall)),
            const SizedBox(width: 8),
            StatusChip(status: r.chipStatus, label: r.stageLabel),
          ]),
          const SizedBox(height: 8),
          Text(r.detail, maxLines: 4, overflow: TextOverflow.ellipsis),
          const SizedBox(height: 8),
          if (r.requestedAt != null) Text(Fmt.date(r.requestedAt!), style: small),
          if (r.deliveryPlace != null) Text('Entrega: ${r.deliveryPlace}', style: small),
          if (r.stage == 'rejected')
            Text('Rechazado${r.reviewedBy != null ? ' por ${r.reviewedBy}' : ''}${(r.notes ?? '').isNotEmpty ? ': ${r.notes}' : ''}', style: small),
        ]),
      ),
    );
  }
}
