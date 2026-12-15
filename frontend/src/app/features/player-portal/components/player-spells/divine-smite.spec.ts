import { describe, expect, it } from 'vitest';
import { divineSmiteSpell } from './divine-smite';

describe('divineSmiteSpell', () => {
  it('projects the configured feature icon without changing casting availability', () => {
    const iconUrl = '/api/reference/icons/image/smite.webp';
    const original = divineSmiteSpell([]);
    const decorated = divineSmiteSpell([], iconUrl);
    expect(decorated.details?.iconUrl).toBe(iconUrl);
    expect(decorated.castingAvailability).toEqual(original.castingAvailability);
    expect(decorated.key).toBe(original.key);
  });
});
