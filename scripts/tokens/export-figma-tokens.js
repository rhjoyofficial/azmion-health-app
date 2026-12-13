// Figma Plugin API script (read-only) that produces design/tokens/figma-tokens.json.
// Run it with the Figma MCP tool `use_figma` on file ZwupI8SFRsgTUa8nXdtSSp (load the skill
// figma:figma-use first), then save the returned object as design/tokens/figma-tokens.json and
// run `pnpm tokens` in apps/server. It never writes to the Figma file.
// Plan: sdlc/0001-health-app-build/plan-WP-06.md decision 1 and R16 (counts in `meta`).

const hex = (v) =>
    Math.round(v * 255)
        .toString(16)
        .padStart(2, '0')
        .toUpperCase();
const colour = (c) =>
    '#' + hex(c.r) + hex(c.g) + hex(c.b) + ('a' in c && c.a < 1 ? hex(c.a) : '');
const weights = { Regular: 400, Medium: 500, 'Semi Bold': 600, SemiBold: 600, Bold: 700, 'Extra Bold': 800 };

const collections = await figma.variables.getLocalVariableCollectionsAsync();
const byId = {};
for (const c of collections) {
    for (const id of c.variableIds) {
        byId[id] = await figma.variables.getVariableByIdAsync(id);
    }
}

const out = {
    meta: {
        source: 'Figma file ' + figma.fileKey + ', page 03 Design System',
        exported: new Date().toISOString().slice(0, 10),
        collections: {},
    },
    color: {},
    size: {},
    theme: {},
    themeResolved: {},
    textStyles: {},
    effectStyles: {},
};

for (const c of collections) {
    const modes = {};
    for (const m of c.modes) {
        modes[m.name] = c.variableIds.filter((id) => byId[id].valuesByMode[m.modeId] !== undefined).length;
    }
    out.meta.collections[c.name] = { id: c.id, modes };

    for (const id of c.variableIds) {
        const v = byId[id];
        if (c.name === 'Color') {
            out.color[v.name] = colour(v.valuesByMode[c.defaultModeId]);
        } else if (c.name === 'Size') {
            out.size[v.name] = v.valuesByMode[c.defaultModeId];
        } else if (c.name === 'Theme') {
            out.theme[v.name] = {};
            out.themeResolved[v.name] = {};
            for (const m of c.modes) {
                const raw = v.valuesByMode[m.modeId];
                const target = byId[raw.id];
                out.theme[v.name][m.name] = target.name;
                const primitiveMode = Object.keys(target.valuesByMode)[0];
                out.themeResolved[v.name][m.name] = colour(target.valuesByMode[primitiveMode]);
            }
        }
    }
}

const textStyles = await figma.getLocalTextStylesAsync();
for (const s of textStyles) {
    const style = {
        family: s.fontName.family,
        weight: weights[s.fontName.style],
        size: s.fontSize,
        lineHeight: s.lineHeight.value,
        letterSpacing: Math.round(s.letterSpacing.value * 10) / 10,
    };
    if (s.textCase === 'UPPER') {
        style.textCase = 'upper';
    }
    out.textStyles[s.name] = style;
}
out.meta.textStyles = textStyles.length;

const effectStyles = await figma.getLocalEffectStylesAsync();
for (const s of effectStyles) {
    out.effectStyles[s.name] = s.effects.map((e) => ({
        x: e.offset.x,
        y: e.offset.y,
        blur: e.radius,
        spread: e.spread ?? 0,
        color: colour(e.color).padEnd(9, 'F'),
    }));
}
out.meta.effectStyles = effectStyles.length;

return out;
