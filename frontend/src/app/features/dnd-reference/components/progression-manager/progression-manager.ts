import { REFERENCE_VIEW_ORIGIN, REFERENCE_READ_ONLY, matchesReferenceOrigin } from '@core/services/reference-editor-context';
import { Component, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ReferenceCatalogueEditorApiService } from '@core/services/reference-catalogue-editor-api.service';
import {
  ProgressionReference,
  ProgressionStageReference,
  SaveProgressionPayload,
  SaveProgressionStagePayload,
  ProgressionAdjustmentRuleReference,
  SaveProgressionAdjustmentRulePayload,
} from '../../../../core/services/legacy-dnd-reference-api.service';

interface ProgressionForm {
  defaultCastingAbility: string | null;
  irreversible: boolean;
  slug: string;
  name: string;
  description: string;
  minimumValue: number;
  maximumValue: number | null;
  accentColor: string;
  gainLabel: string;
  spendLabel: string;
  custom: boolean;
  bulkAdjustmentEnabled: boolean,
}

interface StageForm {
  id: number | null;
  label: string;
  description: string;
  minimumValue: number;
  maximumValue: number | null;
  iconUrl: string;
  displayOrder: number;
}

type ProgressionEditorTab = 'general' | 'stages' | 'rules';

@Component({
  selector: 'app-progression-manager',
  standalone: true,
  imports: [FormsModule],
  providers: [ReferenceCatalogueEditorApiService],
  templateUrl: './progression-manager.html',
  styleUrl: './progression-manager.scss',
})
export class ProgressionManager {
  protected readonly contextReadOnly = inject(REFERENCE_READ_ONLY);
  protected readonly viewOrigin = inject(REFERENCE_VIEW_ORIGIN);

  private readonly api = inject(ReferenceCatalogueEditorApiService);
  readonly readOnly = computed(() => this.contextReadOnly || this.selectedProgressionId() !== null && this.selectedProgression()?.editable !== true);

  readonly progressions = signal<ProgressionReference[]>([]);
  readonly selectedProgressionId = signal<number | null>(null);
  readonly activeTab = signal<ProgressionEditorTab>('general');
  readonly search = signal('');
  readonly loading = signal(false);
  readonly submitting = signal(false);
  readonly deleting = signal(false);
  readonly stageSubmitting = signal(false);
  readonly ruleSubmitting = signal(false);
  readonly ruleDirections = ['gain', 'loss'] as const;
  ruleForm: SaveProgressionAdjustmentRulePayload & { id: number | null } = this.emptyRuleForm();
  readonly error = signal<string | null>(null);
  readonly success = signal<string | null>(null);

  form: ProgressionForm = this.emptyForm();
  stageForm: StageForm = this.emptyStageForm();

  readonly selectedProgression = computed(() =>
    this.progressions().find(
      progression =>
        progression.id === this.selectedProgressionId(),
    ) ?? null,
  );

  readonly filteredProgressions = computed(() => {
    const search = this.search().trim().toLowerCase();

    if (!search) {
      return this.progressions().filter(item => matchesReferenceOrigin(item, this.viewOrigin));
    }

    return this.progressions().filter(item => matchesReferenceOrigin(item, this.viewOrigin)).filter(progression =>
      progression.name.toLowerCase().includes(search)
      || progression.slug.toLowerCase().includes(search),
    );
  });

  constructor() {
    this.loadData();
  }

  loadData(): void {
    this.loading.set(true);
    this.error.set(null);

    this.api.getProgressions().subscribe({
      next: response => {
        this.progressions.set(response.progressions);
        this.loading.set(false);
      },
      error: error => {
        this.error.set(
          error?.error?.message
          ?? 'Impossible de charger les progressions.',
        );
        this.loading.set(false);
      },
    });
  }

  selectTab(tab: ProgressionEditorTab): void {
    if (tab !== 'general' && !this.selectedProgression()) {
      return;
    }

    this.activeTab.set(tab);
    this.clearMessages();
  }

  selectProgression(
    progression: ProgressionReference,
  ): void {
    this.activeTab.set('general');
    this.selectedProgressionId.set(progression.id);

    this.form = {
      slug: progression.slug,
      name: progression.name,
      description: progression.description ?? '',
      minimumValue: progression.minimumValue,
      maximumValue: progression.maximumValue,
      accentColor: progression.accentColor ?? '',
      gainLabel: progression.gainLabel ?? '',
      spendLabel: progression.spendLabel ?? '',
      custom: progression.custom,
      bulkAdjustmentEnabled: progression.bulkAdjustmentEnabled,
      defaultCastingAbility: progression.defaultCastingAbility ?? null,
      irreversible: progression.irreversible ?? false,
    };

    this.stageForm = this.emptyStageForm();
    this.ruleForm = this.emptyRuleForm();
    this.clearMessages();
  }

  startNew(): void {
    this.activeTab.set('general');
    this.selectedProgressionId.set(null);
    this.form = this.emptyForm();
    this.stageForm = this.emptyStageForm();
    this.ruleForm = this.emptyRuleForm();
    this.clearMessages();
  }

  private refreshSelectedProgression(
    progression: ProgressionReference,
  ): void {
    this.replaceProgression(progression);
    this.selectedProgressionId.set(progression.id);
  }

  save(): void {
    if (this.readOnly() || this.submitting()) return;
    const payload = this.progressionPayload();

    if (!payload.name.trim() || !payload.slug.trim()) {
      this.error.set(
        'Le nom et le slug sont obligatoires.',
      );
      return;
    }

    this.submitting.set(true);
    this.clearMessages();

    const selectedId = this.selectedProgressionId();

    const request = selectedId === null
      ? this.api.createProgression(payload)
      : this.api.updateProgression(
          selectedId,
          payload,
        );

    request.subscribe({
      next: progression => {
        this.replaceProgression(progression);
        this.selectProgression(progression);
        this.success.set(
          selectedId === null
            ? 'Progression créée.'
            : 'Progression mise à jour.',
        );
        this.submitting.set(false);
      },
      error: error => {
        this.error.set(
          error?.error?.message
          ?? 'Impossible d’enregistrer la progression.',
        );
        this.submitting.set(false);
      },
    });
  }

  deleteProgression(): void {
    if (!this.selectedProgression()?.deletable) return;
    const progression = this.selectedProgression();

    if (!progression) {
      return;
    }

    if (!confirm(
      `Supprimer la progression "${progression.name}" ?`,
    )) {
      return;
    }

    this.deleting.set(true);
    this.clearMessages();

    this.api.deleteProgression(
      progression.id,
    ).subscribe({
      next: () => {
        this.progressions.update(
          progressions =>
            progressions.filter(
              item => item.id !== progression.id,
            ),
        );

        this.startNew();
        this.success.set('Progression supprimée.');
        this.deleting.set(false);
      },
      error: error => {
        this.error.set(
          error?.error?.message
          ?? 'Impossible de supprimer la progression.',
        );
        this.deleting.set(false);
      },
    });
  }

  editStage(
    stage: ProgressionStageReference,
  ): void {
    this.stageForm = {
      id: stage.id,
      label: stage.label,
      description: stage.description ?? '',
      minimumValue: stage.minimumValue,
      maximumValue: stage.maximumValue,
      iconUrl: stage.iconUrl ?? '',
      displayOrder: stage.displayOrder,
    };

    this.clearMessages();
  }

  startNewStage(): void {
    const progression = this.selectedProgression();

    this.stageForm = {
      ...this.emptyStageForm(),
      minimumValue:
        progression?.minimumValue ?? 0,
      displayOrder:
        progression?.stages.length ?? 0,
    };

    this.clearMessages();
  }

  saveStage(): void {
    if (this.readOnly() || this.stageSubmitting()) return;
    const progression = this.selectedProgression();

    if (!progression) {
      this.error.set(
        'Enregistre d’abord la progression.',
      );
      return;
    }

    const payload = this.stagePayload();

    if (!payload.label.trim()) {
      this.error.set(
        'Le nom du palier est obligatoire.',
      );
      return;
    }

    this.stageSubmitting.set(true);
    this.clearMessages();

    const editing = this.stageForm.id !== null;
    const request = this.stageForm.id === null
      ? this.api.createProgressionStage(
          progression.id,
          payload,
        )
      : this.api.updateProgressionStage(
          progression.id,
          this.stageForm.id,
          payload,
        );

    request.subscribe({
      next: updatedProgression => {
        this.refreshSelectedProgression(updatedProgression);
        this.success.set(
          !editing
            ? 'Palier ajouté.'
            : 'Palier mis à jour.',
        );
        this.stageForm = this.emptyStageForm();
        this.stageSubmitting.set(false);
      },
      error: error => {
        this.error.set(
          error?.error?.message
          ?? 'Impossible d’enregistrer le palier.',
        );
        this.stageSubmitting.set(false);
      },
    });
  }

  deleteStage(
    stage: ProgressionStageReference,
  ): void {
    const progression = this.selectedProgression();

    if (!progression) {
      return;
    }

    if (!confirm(
      `Supprimer le palier "${stage.label}" ?`,
    )) {
      return;
    }

    this.clearMessages();

    this.api.deleteProgressionStage(
      progression.id,
      stage.id,
    ).subscribe({
      next: updatedProgression => {
        this.refreshSelectedProgression(updatedProgression);
        this.success.set('Palier supprimé.');
      },
      error: error => {
        this.error.set(
          error?.error?.message
          ?? 'Impossible de supprimer le palier.',
        );
      },
    });
  }

  updateSearch(
    value: string,
  ): void {
    this.search.set(value);
  }

  generateSlug(): void {
    if (!this.form.name.trim()) {
      return;
    }

    this.form.slug = this.form.name
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '');
  }

  private replaceProgression(
    progression: ProgressionReference,
  ): void {
    this.progressions.update(progressions => {
      const exists = progressions.some(
        item => item.id === progression.id,
      );

      const next = exists
        ? progressions.map(item =>
            item.id === progression.id
              ? progression
              : item,
          )
        : [...progressions, progression];

      return next.sort(
        (a, b) =>
          a.name.localeCompare(
            b.name,
            'fr',
          ),
      );
    });
  }

  private progressionPayload(): SaveProgressionPayload {
    return {
      slug: this.form.slug.trim(),
      name: this.form.name.trim(),
      description: this.form.description.trim() || null,
      minimumValue: this.form.minimumValue,
      maximumValue: this.form.maximumValue,
      accentColor: this.form.accentColor.trim() || null,
      gainLabel: this.form.gainLabel.trim() || null,
      spendLabel: this.form.spendLabel.trim() || null,
      custom: this.form.custom,
      bulkAdjustmentEnabled: this.form.bulkAdjustmentEnabled,
      defaultCastingAbility: this.form.defaultCastingAbility,
      irreversible: this.form.irreversible,
    };
  }

  private stagePayload(): SaveProgressionStagePayload {
    return {
      label: this.stageForm.label.trim(),
      description: this.stageForm.description.trim() || null,
      minimumValue:
        this.stageForm.minimumValue,
      maximumValue:
        this.stageForm.maximumValue,
      iconUrl:
        this.stageForm.iconUrl.trim() || null,
      displayOrder:
        this.stageForm.displayOrder,
    };
  }

  private emptyForm(): ProgressionForm {
    return {
      slug: '',
      name: '',
      description: '',
      minimumValue: 0,
      maximumValue: null,
      accentColor: '',
      gainLabel: '',
      spendLabel: '',
      custom: this.api.scope !== 'official',
      bulkAdjustmentEnabled: false,
      defaultCastingAbility: null,
      irreversible: false,
    };
  }

  private emptyStageForm(): StageForm {
    return {
      id: null,
      label: '',
      description: '',
      minimumValue: 0,
      maximumValue: null,
      iconUrl: '',
      displayOrder: 0,
    };
  }

  private clearMessages(): void {
    this.error.set(null);
    this.success.set(null);
  }

  rulesFor(direction: 'gain' | 'loss'): ProgressionAdjustmentRuleReference[] {
    return (this.selectedProgression()?.adjustmentRules ?? [])
      .filter(rule => rule.direction === direction)
      .sort((a, b) => a.displayOrder - b.displayOrder || a.id - b.id);
  }

  newRule(): void {
    this.ruleForm = this.emptyRuleForm();
    this.clearMessages();
  }

  editRule(rule: ProgressionAdjustmentRuleReference): void {
    if (this.ruleSubmitting()) return;
    this.ruleForm = { ...rule, visibleToPlayer: rule.visibleToPlayer ?? false };
    this.clearMessages();
  }

  saveRule(): void {
    if (this.readOnly() || this.ruleSubmitting()) return;
    const progression = this.selectedProgression();
    if (!progression || this.ruleSubmitting()) return;
    const { id, ...fields } = this.ruleForm;
    const payload = { ...fields, description: fields.description.trim(),
      adjustmentLabel: fields.adjustmentLabel.trim(), triggerType: fields.triggerType?.trim() || null };
    if (!payload.description || !payload.adjustmentLabel || !Number.isInteger(payload.displayOrder) || payload.displayOrder < 0) {
      this.error.set('Description, variation et ordre entier positif ou nul sont obligatoires.');
      return;
    }
    this.ruleSubmitting.set(true);
    this.clearMessages();
    const request = id === null
      ? this.api.createProgressionAdjustmentRule(progression.id, payload)
      : this.api.updateProgressionAdjustmentRule(progression.id, id, payload);
    request.subscribe({
      next: updated => {
        this.replaceProgression(updated);
        if (this.selectedProgressionId() === progression.id) {
          this.ruleForm = this.emptyRuleForm();
          this.success.set(id === null ? 'Règle ajoutée.' : 'Règle mise à jour.');
        }
        this.ruleSubmitting.set(false);
      },
      error: error => {
        this.error.set(error?.error?.message ?? 'Impossible d’enregistrer la règle.');
        this.ruleSubmitting.set(false);
      },
    });
  }

  deleteRule(rule: ProgressionAdjustmentRuleReference): void {
    if (this.readOnly()) return;
    const progression = this.selectedProgression();
    if (!progression || this.ruleSubmitting() || !confirm('Supprimer cette règle de progression ?')) return;
    this.ruleSubmitting.set(true);
    this.clearMessages();
    this.api.deleteProgressionAdjustmentRule(progression.id, rule.id).subscribe({
      next: updated => {
        this.replaceProgression(updated);
        if (this.selectedProgressionId() === progression.id && this.ruleForm.id === rule.id) this.ruleForm = this.emptyRuleForm();
        this.ruleSubmitting.set(false);
        this.success.set('Règle supprimée.');
      },
      error: error => {
        this.error.set(error?.error?.message ?? 'Impossible de supprimer la règle.');
        this.ruleSubmitting.set(false);
      },
    });
  }

  private emptyRuleForm(): SaveProgressionAdjustmentRulePayload & { id: number | null } {
    return { id: null, direction: 'gain', triggerType: null, description: '', adjustmentLabel: '', displayOrder: 0, visibleToPlayer: false };
  }
}
